<?php

namespace App\Console\Commands;

use App\Http\Services\AppServices\InvitationAccessService;
use App\Models\EventPlan;
use App\Models\Events;
use App\Models\EventType;
use App\Models\Guest;
use App\Models\InvitationTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Creates or refreshes ONLY the public sample invitation the landing links to ("Ver una de ejemplo"):
 * one published quince, one guest with the demo code, owned by a dedicated system user.
 *
 * Idempotent: it only ever writes rows that belong to the demo event and the demo user. If the slug is taken by an
 * event owned by someone else it aborts instead of overwriting.
 */
class DemoPublicInvitation extends Command
{
    protected $signature = 'demo:public-invitation
        {--template= : Slug of the invitation template to use (default: the free Clásica for quinceañeras)}
        {--force : Required to write when APP_ENV=production}';

    protected $description = 'Create or refresh the public sample invitation (slug and code from config/quinvite.php)';

    /** Fixed on purpose: a relative date would drift into the past. Saturday. */
    private const START = '2027-06-12 19:00:00';

    private const TIMEZONE = 'America/New_York';

    public function handle(): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Esto escribe en producción. Vuelve a ejecutarlo con --force si es lo que quieres.');

            return self::FAILURE;
        }

        $slug = (string) config('quinvite.demo.slug');
        $code = app(InvitationAccessService::class)->normalizeCode((string) config('quinvite.demo.code'));
        $email = Str::lower((string) config('quinvite.demo.owner_email'));

        if ($slug === '' || $code === '' || $email === '') {
            $this->error('Faltan quinvite.demo.slug, quinvite.demo.code o quinvite.demo.owner_email.');

            return self::FAILURE;
        }

        $type = EventType::query()->where('slug', 'quinceanera')->first();
        $plan = EventPlan::query()->where('slug', 'premium')->first();
        $ownerRole = Role::query()->where('name', 'owner')->where('guard_name', 'web')->first();
        $appRole = Role::query()->where('name', 'appUser')->where('guard_name', 'web')->first();

        if (! $type || ! $plan || ! $ownerRole || ! $appRole) {
            $this->error('Faltan datos de referencia (tipos de evento, planes o roles). Ejecuta primero los seeders de referencia.');

            return self::FAILURE;
        }

        $template = $this->resolveTemplate($type);
        if ($template === false) {
            return self::FAILURE;
        }

        $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        if ($existing && $existing->hasAnyRole(['superadmin', 'support'])) {
            $this->error("{$email} es una cuenta de staff; el dueño de la demo debe ser una cuenta de sistema aparte.");

            return self::FAILURE;
        }

        $event = Events::withTrashed()->where('custom_url_slug', $slug)->first();
        if ($event && ! $this->ownedBy($event, $existing, $ownerRole)) {
            $this->error("El slug «{$slug}» ya existe y pertenece a otra cuenta. No se toca nada.");

            return self::FAILURE;
        }

        DB::transaction(function () use (&$event, &$existing, $slug, $code, $email, $type, $plan, $ownerRole, $appRole, $template) {
            $user = $existing ?? $this->createOwner($email, $appRole);
            $this->line($existing ? "· Dueño: {$email} (ya existía, sin cambios)" : "· Dueño creado: {$email} (contraseña aleatoria, sin rol admin)");

            $start = Carbon::parse(self::START, self::TIMEZONE);
            $attributes = [
                'event_name' => 'Los XV de Valentina',
                'event_description' => 'Celebra con nosotros los quince años de Valentina. Una noche de vals, música y mucha alegría en familia.',
                'event_type_id' => $type->id,
                'event_plan_id' => $plan->id,
                'start_date' => $start,
                'end_date' => $start->copy()->addHours(6),
                'status' => 'published',
                'template_id' => $template->id,
                'locale' => 'es',
                'timezone' => self::TIMEZONE,
                'template_config' => ['sections' => [['type' => 'cover', 'settings' => ['image' => '/demo/valentina-portrait.webp']]]],
            ];

            if ($event) {
                $event->trashed() && $event->restore();
                $event->fill($attributes)->forceFill(['published_at' => $event->published_at ?? now()])->save();
                $this->line("· Evento actualizado: {$event->event_name} (id {$event->id})");
            } else {
                $event = new Events($attributes + ['custom_url_slug' => $slug]);
                $event->forceFill(['published_at' => now()])->save();
                DB::table('event_user_roles')->insert([
                    'event_id' => $event->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->line("· Evento creado: {$event->event_name} (id {$event->id})");
            }

            DB::table('users')->where('id', $user->id)->update(['last_active_event_id' => $event->id]);

            $this->content($event, $start);

            $guest = Guest::withTrashed()->where('event_id', $event->id)->where('code', $code)->first();
            $guestData = [
                'parent_id' => null,
                'name' => 'Rosa Fernández',
                'email' => null,
                'phone' => null,
                'gender' => 'female',
                'rsvp_status' => 'pending',
                'rsvp_status_date' => null,
                'is_vip' => false,
            ];
            if ($guest) {
                $guest->trashed() && $guest->restore();
                $guest->fill($guestData)->save();
            } else {
                $guest = new Guest($guestData + ['event_id' => $event->id, 'code' => $code]);
                $guest->save();
            }
            $this->line("· Invitado: {$guest->name}, código {$code}");

            $this->info("Lista: /i/{$slug}/{$code} (plantilla {$template->slug})");
        });

        return self::SUCCESS;
    }

    /** @return InvitationTemplate|false false after printing the error */
    private function resolveTemplate(EventType $type): InvitationTemplate|false
    {
        $slug = (string) ($this->option('template') ?: 'classic-quinceanera');

        $template = InvitationTemplate::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('event_type_id')->orWhere('event_type_id', $type->id))
            ->first();

        if (! $template) {
            $valid = InvitationTemplate::query()->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('event_type_id')->orWhere('event_type_id', $type->id))
                ->orderBy('slug')->pluck('slug')->implode(', ');
            $this->error("La plantilla «{$slug}» no existe o no sirve para quinceañera. Disponibles: {$valid}");

            return false;
        }

        return $template;
    }

    private function ownedBy(Events $event, ?User $user, Role $ownerRole): bool
    {
        return $user !== null && DB::table('event_user_roles')
            ->where('event_id', $event->id)->where('role_id', $ownerRole->id)->where('user_id', $user->id)->exists()
            && ! DB::table('event_user_roles')
                ->where('event_id', $event->id)->where('user_id', '!=', $user->id)->exists();
    }

    private function createOwner(string $email, Role $appRole): User
    {
        $user = new User(['name' => 'Quinvite Demo', 'email' => $email, 'password' => Hash::make(Str::random(64))]);
        $user->forceFill(['email_verified_at' => now(), 'is_first_login' => false])->save();
        $user->assignRole($appRole);
        DB::table('user_preferences')->updateOrInsert(
            ['user_id' => $user->id],
            ['language' => 'es', 'timezone' => self::TIMEZONE, 'created_at' => now(), 'updated_at' => now()],
        );

        return $user;
    }

    /** Rebuilds the sample's own sections (all of them belong to this event only). */
    private function content(Events $event, Carbon $start): void
    {
        $now = now();
        $id = $event->id;
        $row = fn (array $data) => $data + ['event_id' => $id, 'created_at' => $now, 'updated_at' => $now];

        DB::table('event_locations')->where('event_id', $id)->delete();
        foreach ([
            $row([
                'type' => 'ceremony', 'is_default' => false, 'name' => 'Parroquia Santa María', 'address' => '1100 NW 5th Street',
                'city' => 'Miami', 'state' => 'FL', 'zip_code' => '33125', 'country' => 'Estados Unidos',
                'notes' => 'Estacionamiento en el costado de la iglesia.', 'latitude' => 25.7800, 'longitude' => -80.2150,
            ]),
            $row([
                'type' => 'reception', 'is_default' => true, 'name' => 'Salón Cristal', 'address' => '1200 NW 7th Street',
                'city' => 'Miami', 'state' => 'FL', 'zip_code' => '33125', 'country' => 'Estados Unidos',
                'phone' => '+13055550142', 'notes' => 'Estacionamiento gratuito. Entrada principal por la calle 7.',
                'latitude' => 25.7790, 'longitude' => -80.2180,
            ]),
        ] as $place) {
            DB::table('event_locations')->insert($place + ['phone' => null]);
        }

        DB::table('timelines')->where('event_id', $id)->delete();
        $items = [
            ['16:30', '17:30', 'Ceremonia religiosa', 'Misa de acción de gracias en la parroquia.', 'ceremony'],
            ['19:00', '19:45', 'Recepción', 'Llegada de los invitados, cóctel de bienvenida y fotos.', 'reception'],
            ['19:45', '20:30', 'Entrada de la quinceañera y vals', 'Entrada de Valentina y vals con familiares.', 'waltz'],
            ['20:30', '22:00', 'Cena', 'Servicio de cena para todos los invitados.', 'dinner'],
            ['22:00', '01:00', 'Baile', 'Música en vivo, baile sorpresa y brindis.', 'dance'],
        ];
        foreach ($items as [$from, $to, $title, $description, $type]) {
            $begin = $start->copy()->setTimeFromTimeString($from);
            if ($begin->lt($start->copy()->setTime(12, 0))) {
                $begin->addDay();
            }
            $end = $start->copy()->setTimeFromTimeString($to);
            if ($end->lte($begin)) {
                $end->addDay();
            }
            DB::table('timelines')->insert($row([
                'title' => $title, 'type' => $type, 'description' => $description, 'start_time' => $begin, 'end_time' => $end,
            ]));
        }

        DB::table('dress_codes')->where('event_id', $id)->delete();
        DB::table('dress_codes')->insert($row([
            'dress_code_type' => 'formal',
            'description' => 'Vestimenta formal. Por favor evita el blanco y el fucsia, colores reservados para la quinceañera y su corte.',
            'reserved_colors' => json_encode(['#FFFFFF', '#C2185B']),
        ]));

        DB::table('rsvps')->where('event_id', $id)->delete();
        DB::table('rsvps')->insert($row([
            'title' => 'Confirma tu asistencia',
            'description' => 'Por favor confírmanos si nos acompañarás en esta noche tan especial.',
            'custom_fields' => json_encode([]),
            'confirmation_deadline' => $start->copy()->subDays(15),
        ]));

        DB::table('save_the_dates')->where('event_id', $id)->delete();
        DB::table('save_the_dates')->insert($row([
            'show_countdown' => true,
            'use_add_to_calendar' => true,
            'date_source' => 'event',
            'countdown_units' => json_encode(['days', 'hours', 'minutes']),
            'countdown_finish_behavior' => 'message',
            'calendar_providers' => json_encode(['google', 'apple', 'outlook']),
            'calendar_mode' => 'modal',
        ]));
    }
}
