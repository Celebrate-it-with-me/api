<?php

use App\Http\Services\Admin\Templates\Packages\PackageFiles;
use App\Support\TemplatePackage\Limits;
use App\Support\TemplatePackage\TemplatePackageValidator;
use Tests\Unit\TemplatePackage\PackageBuilder;

afterEach(fn () => PackageBuilder::cleanup());

const MP4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";
const WEBM = "\x1A\x45\xDF\xA3\x01\x00\x00\x00webm";

/** A package with a video entrance; `$video` overrides keys of manifest.entrance.video (null removes nothing, sets null). */
function videoPackage(array $video = [], string $cover = '<div data-entrance="video"><h1>{{ event.name }}</h1></div>'): PackageBuilder
{
    $poster = PackageBuilder::good()->files['assets/img/paper.webp'];

    return PackageBuilder::good()
        ->with('sections/cover.html', $cover)
        ->asset('assets/video/opening.mp4', MP4)
        ->asset('assets/video/opening.webm', WEBM)
        ->asset('assets/img/opening-poster.webp', $poster)
        ->json('manifest.json', fn (array $m) => $m + ['entrance' => ['type' => 'video', 'video' => array_merge([
            'mp4' => 'assets/video/opening.mp4', 'webm' => 'assets/video/opening.webm',
            'poster' => 'assets/img/opening-poster.webp', 'glow' => '#FFF6E6',
        ], $video)]]);
}

it('accepts a video entrance without curtains and publishes the clip', function () {
    $r = videoPackage()->validate();

    expect(PackageBuilder::errors($r))->toBe([])
        ->and(PackageBuilder::warnings($r))->not->toContain('entrance_curtain_missing')
        ->and($r['artifacts']['blobs'])->toHaveKeys(['assets/video/opening.mp4', 'assets/video/opening.webm', 'assets/img/opening-poster.webp'])
        ->and($r['artifacts']['json']['manifest']['entrance']['video']['glow'])->toBe('#FFF6E6')
        ->and(array_column($r['report']['warnings'], 'file'))->not->toContain('assets/video/opening.mp4', 'assets/img/opening-poster.webp');
});

it('accepts a clip without webm nor glow', function () {
    $r = videoPackage(['webm' => null, 'glow' => null])->validate();

    expect(PackageBuilder::errors($r))->toBe([]);
});

it('requires the manifest entrance when the cover uses data-entrance="video"', function (callable $edit) {
    expect(PackageBuilder::errors(videoPackage()->json('manifest.json', $edit)->validate()))->toContain('entrance_video_missing');
})->with([
    'no entrance' => [fn (array $m) => array_diff_key($m, ['entrance' => 1])],
    'no video' => [fn (array $m) => array_replace($m, ['entrance' => ['type' => 'video']])],
    'no mp4' => [function (array $m) {
        unset($m['entrance']['video']['mp4']);

        return $m;
    }],
    'no poster' => [function (array $m) {
        unset($m['entrance']['video']['poster']);

        return $m;
    }],
]);

it('refuses an entrance of another shape', function (mixed $entrance) {
    $r = videoPackage()->json('manifest.json', fn (array $m) => array_replace($m, ['entrance' => $entrance]))->validate();

    expect(PackageBuilder::errors($r))->toContain('manifest_invalid');
})->with(['text' => ['video'], 'other type' => [['type' => 'lottie']]]);

it('refuses paths that do not exist or sit in the wrong folder', function (array $video) {
    expect(PackageBuilder::errors(videoPackage($video)->validate()))->toContain('entrance_video_path');
})->with([
    'missing mp4' => [['mp4' => 'assets/video/nope.mp4']],
    'mp4 outside video' => [['mp4' => 'assets/img/paper.webp']],
    'webm that is an mp4' => [['webm' => 'assets/video/opening.mp4']],
    'poster outside img' => [['poster' => 'assets/video/opening.mp4']],
    'poster not a string' => [['poster' => 5]],
]);

it('refuses a glow that is not six hex digits', function (mixed $glow) {
    expect(PackageBuilder::errors(videoPackage(['glow' => $glow])->validate()))->toContain('entrance_glow_invalid');
})->with(['#FFF', '#FFF6E6AA', 'white', "#FFF6E6\n", 16]);

it('refuses a file whose signature is not the one of its extension', function (string $path, string $bytes) {
    expect(PackageBuilder::errors(videoPackage()->with($path, $bytes)->validate()))->toContain('video_invalid');
})->with([
    'mp4' => ['assets/video/opening.mp4', WEBM],
    'webm' => ['assets/video/opening.webm', MP4],
    'text' => ['assets/video/opening.mp4', 'hello'],
]);

it('refuses videos outside assets/video/', function () {
    expect(PackageBuilder::errors(videoPackage()->asset('assets/img/clip.mp4', MP4)->validate()))->toContain('ext_not_allowed');
});

it('limits the size of one video, of all of them and how many there are', function () {
    $big = MP4 . random_bytes(1_300_000);
    expect(PackageBuilder::errors(videoPackage()->with('assets/video/opening.mp4', $big)->validate()))->toContain('video_too_large')
        ->and(PackageBuilder::errors(videoPackage()->with('assets/video/opening.mp4', MP4 . random_bytes(2_700_000))->validate()))->toContain('video_too_large')
        ->and(PackageBuilder::errors(videoPackage()->asset('assets/video/third.mp4', MP4)->validate()))->toContain('video_too_large');

    $limits = new Limits;
    $limits->videoTotalBytes = 30;
    $r = (new TemplatePackageValidator($limits))->validate(videoPackage()->zip());
    expect(PackageBuilder::errors($r))->toContain('video_too_large');
});

it('leaves videos out of the weight budgets but counts the poster in the first fold', function () {
    $plain = videoPackage()->validate()['report']['stats'];
    $heavy = videoPackage()->with('assets/video/opening.mp4', MP4 . random_bytes(1_100_000))->validate();

    expect(PackageBuilder::errors($heavy))->toBe([])
        ->and($heavy['report']['stats']['runtimeBytes'])->toBe($plain['runtimeBytes'])
        ->and($heavy['report']['stats']['firstFoldBytes'])->toBe($plain['firstFoldBytes']);

    $noPoster = videoPackage([], '<div><h1>{{ event.name }}</h1></div>')->json('manifest.json', fn (array $m) => array_diff_key($m, ['entrance' => 1]))->validate();
    expect($plain['firstFoldBytes'])->toBeGreaterThan($noPoster['report']['stats']['firstFoldBytes']);
});

it('does not let the html draw a video', function () {
    $r = videoPackage([], '<div data-entrance="video"><img src="assets/video/opening.mp4" alt="" width="1" height="1"></div>')->validate();

    expect(PackageBuilder::errors($r))->toContain('html_url_forbidden');
});

it('serves both containers with their video content type', function () {
    expect(PackageFiles::mime('assets/video/opening.mp4'))->toBe('video/mp4')
        ->and(PackageFiles::mime('assets/video/opening.webm'))->toBe('video/webm');
});

it('does not let the css load a video with the page', function (string $declaration) {
    $package = videoPackage();
    $r = $package->with('theme.css', $package->files['theme.css'] . "\n.pkg-clip { {$declaration} }\n")->validate();

    expect(PackageBuilder::errors($r))->toContain('css_url_external');
})->with([
    'background-image mp4' => ['background-image: url(assets/video/opening.mp4)'],
    'background-image webm, quoted' => ['background-image: url("assets/video/opening.webm")'],
    'background shorthand' => ['background: url(assets/video/opening.mp4) no-repeat'],
    'mask-image' => ['mask-image: url(assets/video/opening.mp4)'],
    'content' => ['content: url(assets/video/opening.mp4)'],
]);

it('still lets the css draw the poster', function () {
    $package = videoPackage();
    $r = $package->with('theme.css', $package->files['theme.css'] . "\n.pkg-clip { background-image: url(assets/img/opening-poster.webp) }\n")->validate();

    expect(PackageBuilder::errors($r))->toBe([]);
});
