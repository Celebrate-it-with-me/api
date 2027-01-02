<?php

use App\Support\TemplatePackage\Limits;
use App\Support\TemplatePackage\TemplatePackageValidator;
use Tests\Unit\TemplatePackage\PackageBuilder;

afterEach(fn () => PackageBuilder::cleanup());

const TRIGGER = [
    'image' => 'assets/img/trigger.webp',
    'label' => ['es' => 'Front Row · Toca para entrar', 'en' => 'Front Row · Tap to enter'],
    'textBox' => ['x' => 12, 'y' => 30, 'w' => 76, 'h' => 50],
    'labelColor' => '#3A1D27',
    'placement' => 'bottom',
    'motion' => 'sway',
];

/** A jardin package whose manifest declares `entrance.trigger`. */
function triggerPackage(mixed $trigger = TRIGGER): PackageBuilder
{
    return PackageBuilder::good()
        ->with('sections/cover.html', '<div data-entrance="jardin"><h1>{{ event.name }}</h1></div>')
        ->asset('assets/img/trigger.webp', PackageBuilder::good()->files['assets/img/paper.webp'])
        ->json('manifest.json', fn (array $m) => $m + ['entrance' => ['type' => 'jardin', 'trigger' => $trigger]]);
}

it('accepts a trigger on a jardin entrance and keeps only the keys of the contract', function () {
    $r = triggerPackage(TRIGGER + ['html' => '<b>x</b>'])->validate();

    expect(PackageBuilder::errors($r))->toBe([])
        ->and($r['artifacts']['json']['manifest']['entrance'])->toBe(['type' => 'jardin', 'trigger' => TRIGGER])
        ->and($r['artifacts']['blobs'])->toHaveKey('assets/img/trigger.webp')
        ->and(array_column($r['report']['warnings'], 'file'))->not->toContain('assets/img/trigger.webp');
});

it('accepts a trigger that only brings its image, as webp or png', function (string $path, string $bytes) {
    $r = triggerPackage(['image' => $path])->asset($path, $bytes)->validate();

    expect(PackageBuilder::errors($r))->toBe([]);
})->with([
    'png' => ['assets/img/seal.png', PackageBuilder::noisyPng(40)],
    'outside img' => ['assets/seal.png', PackageBuilder::noisyPng(40)],
]);

it('accepts a trigger on a video entrance', function () {
    $r = triggerPackage()
        ->with('sections/cover.html', '<div data-entrance="video"><h1>{{ event.name }}</h1></div>')
        ->asset('assets/video/opening.mp4', "\x00\x00\x00\x18ftypmp42" . str_repeat('a', 88))
        ->json('manifest.json', fn (array $m) => array_replace($m, ['entrance' => [
            'type' => 'video', 'video' => ['mp4' => 'assets/video/opening.mp4', 'poster' => 'assets/img/paper.webp'], 'trigger' => TRIGGER,
        ]]))
        ->validate();

    expect(PackageBuilder::errors($r))->toBe([]);
});

it('changes nothing without a trigger', function () {
    $jardin = '<div data-entrance="jardin"><h1>{{ event.name }}</h1></div>';
    $without = PackageBuilder::good()->with('sections/cover.html', $jardin)->validate();
    $declared = PackageBuilder::good()->with('sections/cover.html', $jardin)
        ->json('manifest.json', fn (array $m) => $m + ['entrance' => ['type' => 'jardin', 'trigger' => null]])
        ->validate();

    expect(PackageBuilder::errors($without))->toBe([])
        ->and(PackageBuilder::errors($declared))->toBe([])
        ->and($declared['report']['warnings'])->toBe($without['report']['warnings'])
        ->and($declared['report']['stats']['firstFoldBytes'])->toBe($without['report']['stats']['firstFoldBytes']);
});

it('refuses a video inside a jardin entrance', function () {
    $r = triggerPackage()->json('manifest.json', function (array $m) {
        $m['entrance']['video'] = ['mp4' => 'assets/video/opening.mp4'];

        return $m;
    })->validate();

    expect(PackageBuilder::errors($r))->toContain('manifest_invalid');
});

it('refuses a trigger that is not an object', function () {
    expect(PackageBuilder::errors(triggerPackage('pass')->validate()))->toContain('entrance_trigger_invalid');
});

it('refuses a missing image or one of another kind or folder', function (mixed $image) {
    $r = triggerPackage(array_replace(TRIGGER, ['image' => $image]))->validate();

    expect(PackageBuilder::errors($r))->toContain('entrance_trigger_image');
})->with([
    'none' => [null],
    'not a string' => [7],
    'does not exist' => ['assets/img/nope.webp'],
    'jpg' => ['assets/img/trigger.jpg'],
    'svg' => ['assets/img/trigger.svg'],
    'outside assets' => ['preview/mobile.png'],
    'trailing newline' => ["assets/img/trigger.webp\n"],
]);

it('limits the weight of the image', function () {
    $limits = new Limits;
    expect($limits->triggerBytes)->toBe(204_800);

    $heavy = triggerPackage(['image' => 'assets/img/seal.png'])->asset('assets/img/seal.png', PackageBuilder::noisyPng(300))->validate();
    expect(PackageBuilder::errors($heavy))->toBe(['entrance_trigger_too_large']);

    $limits->triggerBytes = 10;
    $r = (new TemplatePackageValidator($limits))->validate(triggerPackage()->zip());
    expect(PackageBuilder::errors($r))->toBe(['entrance_trigger_too_large']);
});

it('counts the image in the first fold', function () {
    $plain = triggerPackage(null)->without('assets/img/trigger.webp')->json('manifest.json', function (array $m) {
        array_pop($m['assetsCredits']);

        return $m;
    })->validate();
    $with = triggerPackage()->validate();

    expect(PackageBuilder::errors($plain))->toBe([])
        ->and($with['report']['stats']['firstFoldBytes'])->toBeGreaterThan($plain['report']['stats']['firstFoldBytes']);
});

it('refuses each field out of its rule', function (string $field, mixed $value, string $code) {
    $r = triggerPackage(array_replace(TRIGGER, [$field => $value]))->validate();

    expect(PackageBuilder::errors($r))->toBe([$code]);
})->with([
    'label as text' => ['label', 'Toca', 'entrance_trigger_label'],
    'label without en' => ['label', ['es' => 'Toca'], 'entrance_trigger_label'],
    'empty label' => ['label', ['es' => '', 'en' => 'Tap'], 'entrance_trigger_label'],
    'long label' => ['label', ['es' => str_repeat('á', 41), 'en' => 'Tap'], 'entrance_trigger_label'],
    'label with markup' => ['label', ['es' => '<b>Toca</b>', 'en' => 'Tap'], 'entrance_trigger_label'],
    'label with a line break' => ['label', ['es' => "To\nca", 'en' => 'Tap'], 'entrance_trigger_label'],
    'box as text' => ['textBox', '10%', 'entrance_trigger_text_box'],
    'box without h' => ['textBox', ['x' => 1, 'y' => 1, 'w' => 1], 'entrance_trigger_text_box'],
    'negative box' => ['textBox', ['x' => -1, 'y' => 1, 'w' => 1, 'h' => 1], 'entrance_trigger_text_box'],
    'box over 100' => ['textBox', ['x' => 1, 'y' => 1, 'w' => 100.5, 'h' => 1], 'entrance_trigger_text_box'],
    'box of strings' => ['textBox', ['x' => '1', 'y' => 1, 'w' => 1, 'h' => 1], 'entrance_trigger_text_box'],
    'named color' => ['labelColor', 'white', 'entrance_trigger_color'],
    'four digit color' => ['labelColor', '#FFFF', 'entrance_trigger_color'],
    'color with newline' => ['labelColor', "#FFF\n", 'entrance_trigger_color'],
    'color as number' => ['labelColor', 16, 'entrance_trigger_color'],
    'placement' => ['placement', 'top', 'entrance_trigger_placement'],
    'placement as list' => ['placement', ['bottom'], 'entrance_trigger_placement'],
    'motion' => ['motion', 'spin', 'entrance_trigger_motion'],
]);

it('accepts the edges of every rule', function (string $field, mixed $value) {
    $r = triggerPackage(array_replace(TRIGGER, [$field => $value]))->validate();

    expect(PackageBuilder::errors($r))->toBe([]);
})->with([
    'label of 40' => ['label', ['es' => str_repeat('á', 40), 'en' => 'Tap']],
    'full box with decimals' => ['textBox', ['x' => 0, 'y' => 0.5, 'w' => 100, 'h' => 100]],
    'short color' => ['labelColor', '#fff'],
    'center' => ['placement', 'center'],
    'float' => ['motion', 'float'],
    'none' => ['motion', 'none'],
]);
