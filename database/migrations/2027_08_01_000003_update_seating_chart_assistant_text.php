<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The `seating_chart` step now reports "X of Y people seated; Z still to seat" (Seating 1.5). The seeder only creates
 * missing tasks, so an existing catalog row is updated here, and only while it still holds the original text: a reason
 * the admin edited is never overwritten.
 */
return new class extends Migration
{
    private const OLD_ES = 'Con los confirmados ya puedes acomodar a todos.';

    private const OLD_EN = 'With confirmed guests you can seat everyone.';

    private const NEW_ES = '{seated} de {total} personas sentadas; faltan {unseated} por sentar.';

    private const NEW_EN = '{seated} of {total} people seated; {unseated} still to seat.';

    public function up(): void
    {
        $this->swap('why_es', self::OLD_ES, self::NEW_ES);
        $this->swap('why_en', self::OLD_EN, self::NEW_EN);
    }

    public function down(): void
    {
        $this->swap('why_es', self::NEW_ES, self::OLD_ES);
        $this->swap('why_en', self::NEW_EN, self::OLD_EN);
    }

    private function swap(string $column, string $from, string $to): void
    {
        DB::table('assistant_tasks')->where('key', 'seating_chart')->where($column, $from)->update([$column => $to]);
    }
};
