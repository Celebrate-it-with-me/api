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
    'box as text' => ['textBox', '10%', 'entrance_trigger_label_box'],
    'box without h' => ['textBox', ['x' => 1, 'y' => 1, 'w' => 1], 'entrance_trigger_label_box'],
    'negative box' => ['textBox', ['x' => -1, 'y' => 1, 'w' => 1, 'h' => 1], 'entrance_trigger_label_box'],
    'box over 100' => ['textBox', ['x' => 1, 'y' => 1, 'w' => 100.5, 'h' => 1], 'entrance_trigger_label_box'],
    'box of strings' => ['textBox', ['x' => '1', 'y' => 1, 'w' => 1, 'h' => 1], 'entrance_trigger_label_box'],
    'named color' => ['labelColor', 'white', 'entrance_trigger_color'],
    'four digit color' => ['labelColor', '#FFFF', 'entrance_trigger_color'],
    'color with newline' => ['labelColor', "#FFF\n", 'entrance_trigger_color'],
    'color as number' => ['labelColor', 16, 'entrance_trigger_color'],
    'placement' => ['placement', 'top', 'entrance_trigger_placement'],
    'placement as list' => ['placement', ['bottom'], 'entrance_trigger_placement'],
    'motion' => ['motion', 'spin', 'entrance_trigger_motion'],
    'new label box' => ['labelBox', ['x' => 1], 'entrance_trigger_label_box'],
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
    'pulse' => ['motion', 'pulse'],
    'label box' => ['labelBox', ['x' => 5, 'y' => 5, 'w' => 90, 'h' => 20]],
    'none' => ['motion', 'none'],
]);

const AREA = ['x' => 10, 'y' => 55.5, 'w' => 80, 'h' => 30];

/** A video package whose trigger is a region of the poster. */
function scenePackage(array $trigger = ['area' => AREA]): PackageBuilder
{
    return PackageBuilder::good()
        ->with('sections/cover.html', '<div data-entrance="video"><h1>{{ event.name }}</h1></div>')
        ->asset('assets/video/opening.mp4', "\x00\x00\x00\x18ftypmp42" . str_repeat('a', 88))
        ->json('manifest.json', fn (array $m) => $m + ['entrance' => [
            'type' => 'video', 'video' => ['mp4' => 'assets/video/opening.mp4', 'poster' => 'assets/img/paper.webp'], 'trigger' => $trigger,
        ]]);
}

it('accepts a scene trigger on a video entrance', function (array $extra) {
    $trigger = ['area' => AREA] + $extra;
    $r = scenePackage($trigger)->validate();

    expect(PackageBuilder::errors($r))->toBe([])
        ->and($r['artifacts']['json']['manifest']['entrance']['trigger'])->toBe($trigger);
})->with([
    'only the area' => [[]],
    'with words and pulse' => [['label' => ['es' => 'Toca la revista para abrir', 'en' => 'Tap the magazine to open'], 'labelBox' => AREA, 'motion' => 'pulse']],
    'still' => [['motion' => 'none']],
]);

it('accepts an area that reaches the edges', function () {
    $r = scenePackage(['area' => ['x' => 33.3, 'y' => 0, 'w' => 66.7, 'h' => 100]])->validate();

    expect(PackageBuilder::errors($r))->toBe([]);
});

it('refuses an area out of the poster or badly formed', function (mixed $area) {
    expect(PackageBuilder::errors(scenePackage(['area' => $area])->validate()))->toBe(['entrance_trigger_area']);
})->with([
    'text' => ['all'],
    'no h' => [['x' => 1, 'y' => 1, 'w' => 1]],
    'negative' => [['x' => -1, 'y' => 1, 'w' => 1, 'h' => 1]],
    'too wide' => [['x' => 30, 'y' => 0, 'w' => 71, 'h' => 10]],
    'too tall' => [['x' => 0, 'y' => 90, 'w' => 10, 'h' => 10.5]],
]);

it('requires exactly one of image and area', function () {
    $none = triggerPackage(['label' => ['es' => 'Toca', 'en' => 'Tap']])->validate();
    $both = scenePackage(['area' => AREA, 'image' => 'assets/img/paper.webp'])->validate();

    expect(PackageBuilder::errors($none))->toBe(['entrance_trigger_mode'])
        ->and(PackageBuilder::errors($both))->toBe(['entrance_trigger_mode']);
});

it('refuses an area on a jardin entrance, which has no poster', function () {
    expect(PackageBuilder::errors(triggerPackage(['area' => AREA])->validate()))->toBe(['entrance_trigger_area']);
});

it('refuses the movements of an image on a scene trigger', function (string $motion) {
    expect(PackageBuilder::errors(scenePackage(['area' => AREA, 'motion' => $motion])->validate()))->toBe(['entrance_trigger_motion']);
})->with(['sway', 'float']);

it('ignores the placement of a scene trigger with a warning', function (string $placement) {
    $r = scenePackage(['area' => AREA, 'placement' => $placement])->validate();

    expect(PackageBuilder::errors($r))->toBe([])
        ->and(PackageBuilder::warnings($r))->toContain('entrance_trigger_placement_ignored');
})->with(['bottom', 'top']);
