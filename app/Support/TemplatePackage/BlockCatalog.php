<?php

namespace App\Support\TemplatePackage;

/**
 * Closed catalogs of the HTML dialect (model A): system blocks `<q-*>` with their props, template variables with
 * their filters, and declarative behaviors (`data-*`). The renderer of the app must implement exactly the same
 * tables; the server and the app both reject anything outside them.
 */
class BlockCatalog
{
    public const SECTION_TYPES = [
        'cover', 'itinerary', 'locations', 'dress_code', 'padrinos', 'gallery', 'rsvp', 'music', 'closing', 'countdown', 'save_the_date',
        'comments', 'tables', 'suggested_music',
    ];

    /**
     * Sections whose `editable.json` may carry an `image` field (`bind: {section, setting: "image"}`): the cover (its own
     * photo, `<q-cover-photo>`) and the image zones (`<q-section-image>`, one per section). Closed list: widen it with a
     * minor change and the block's scope.
     */
    public const IMAGE_ZONE_SECTIONS = ['cover', ...self::ZONE_SECTIONS];

    /**
     * Sections that may hold a `<q-section-image>` (the cover has its own photo block). Decided by the owner on 2026-12-29:
     * the content sections and the closing; never the functional modules (rsvp, gallery, music, comments, tables,
     * suggested music), where a photo behind would get in the way of the form or the controls. `countdown` and
     * `save_the_date` are blocks, not section types of an invitation (`config('invitation.section_types')`), so there is no
     * section for a photo to sit behind: they are not in the list.
     */
    public const ZONE_SECTIONS = ['itinerary', 'locations', 'dress_code', 'padrinos', 'closing'];

    /** How a `<q-section-image>` is placed: in the flow of the section (default) or as the background of the section. */
    public const ZONE_MODES = ['flow', 'bg'];

    /**
     * Sections whose behavior lives in a system block: a package that designs `sections/<type>.html` without the block
     * gets a `section_without_block` warning (the file would be a design without functionality). Section type => block.
     */
    public const SECTION_BLOCKS = ['comments' => 'comments', 'tables' => 'tables', 'suggested_music' => 'suggested-music'];

    /**
     * Blocks of premium modules (the organizer can switch the module on). A package whose HTML carries none of a
     * block gets a `module_block_missing` warning, once per block (never an error). Extend here.
     */
    public const MODULE_BLOCKS = ['comments', 'tables', 'suggested-music'];

    /**
     * Module (catalog key) => block that draws it, for the modules a template can fail to support. A template whose
     * package lacks the block cannot show the module (see ModuleSupport). Keep `MODULE_BLOCKS` equal to its values.
     */
    public const MODULE_BLOCK_BY_MODULE = ['comments' => 'comments', 'seating' => 'tables', 'suggested_music' => 'suggested-music'];

    /**
     * The 23 system blocks. Prop types: ['enum', [values]], ['int', min, max], ['bool'], ['pattern', regex]. `max` =
     * occurrences per package file; `scope` = where it may appear (`any`, `layout`, `section:<type>[|<type>...]`). All blocks are
     * leaves in v1 (no children). `frame` is shared by the blocks that draw a section: `full` = heading, ornament and
     * panel of the engine, `no-title` = without the heading (the package writes its own), `bare` = only the content.
     */
    public const BLOCKS = [
        'rsvp' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['card', 'paper', 'inline']]], 'max' => 1, 'scope' => 'section:rsvp'],
        'gallery' => ['props' => ['frame' => self::FRAME, 'layout' => ['enum', ['grid', 'carousel']], 'columns' => ['int', 2, 4], 'max' => ['int', 1, 40], 'captions' => ['bool']], 'max' => 1, 'scope' => 'any'],
        'music' => ['props' => ['variant' => ['enum', ['bar', 'button']]], 'max' => 1, 'scope' => 'any'],
        'countdown' => ['props' => ['frame' => self::FRAME, 'format' => ['enum', ['full', 'compact']]], 'max' => 1, 'scope' => 'any'],
        'locations' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['list', 'cards']], 'maps' => ['bool']], 'max' => 1, 'scope' => 'any'],
        'itinerary' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['timeline', 'list']]], 'max' => 1, 'scope' => 'any'],
        'dress-code' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['plain', 'swatches']]], 'max' => 1, 'scope' => 'any'],
        'padrinos' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['list', 'grid']]], 'max' => 1, 'scope' => 'any'],
        'date' => ['props' => ['format' => ['enum', ['columns', 'ring', 'inline']], 'weekday' => ['enum', ['short', 'long', 'none']], 'month' => ['enum', ['short', 'long']], 'time' => ['bool']], 'max' => 3, 'scope' => 'any'],
        'names' => ['props' => ['tag' => ['enum', ['h1', 'h2', 'p', 'div']], 'script' => ['bool']], 'max' => 2, 'scope' => 'any'],
        'cover-photo' => ['props' => ['aspect' => ['enum', ['4:5', '3:4', '16:10', '1:1']], 'fit' => ['enum', ['cover', 'contain']], 'focus' => ['pattern', '/^\d{1,3}% \d{1,3}%$/'], 'priority' => ['bool']], 'max' => 1, 'scope' => 'any'],
        'language-switch' => ['props' => ['variant' => ['enum', ['buttons', 'dropdown']]], 'max' => 1, 'scope' => 'any'],
        'cta' => ['props' => ['action' => ['enum', ['confirm', 'calendar', 'locations']], 'variant' => ['enum', ['fill', 'outline']]], 'max' => 4, 'scope' => 'any'],
        'seats' => ['props' => [], 'max' => 1, 'scope' => 'any'],
        'address' => ['props' => ['line' => ['enum', ['name', 'full']]], 'max' => 1, 'scope' => 'any'],
        'guest' => ['props' => ['greeting' => ['bool']], 'max' => 1, 'scope' => 'any'],
        'closing' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['band', 'plain']]], 'max' => 1, 'scope' => 'any'],
        'save-the-date' => ['props' => ['frame' => self::FRAME, 'calendar' => ['bool']], 'max' => 1, 'scope' => 'any'],
        'comments' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['list', 'cards']], 'max' => ['int', 1, 20]], 'max' => 1, 'scope' => 'any'],
        'tables' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['inline', 'card']]], 'max' => 1, 'scope' => 'any'],
        'suggested-music' => ['props' => ['frame' => self::FRAME, 'variant' => ['enum', ['list', 'cards']]], 'max' => 1, 'scope' => 'any'],
        'sections' => ['props' => [], 'max' => 1, 'scope' => 'layout'],
        // The picture the template places in an image zone of a section; the organizer's file never reaches the package.
        'section-image' => ['props' => ['aspect' => ['enum', ['16:10', '4:3', '1:1', '3:4', '4:5', '21:9']], 'fit' => ['enum', ['cover', 'contain']], 'priority' => ['bool'], 'mode' => ['enum', self::ZONE_MODES]], 'max' => 1, 'scope' => 'section:itinerary|locations|dress_code|padrinos|closing'],
    ];

    private const FRAME = ['enum', ['full', 'no-title', 'bare']];

    /**
     * Template variables. Each lists the contexts it exists in and its filters. No expressions, no arguments.
     * Dates are rendered by the system in the event timezone and the visitor language.
     */
    public const VARS = [
        'event.name' => ['string', 'any'],
        'event.description' => ['string', 'any'],
        'event.date' => ['date', 'any'],
        'event.time' => ['string', 'any'],
        'guest.name' => ['string', 'any'],
        'guest.first_name' => ['string', 'any'],
        'rsvp.seats' => ['int', 'any'],
        'rsvp.deadline' => ['date', 'any'],
        'section.title' => ['string', 'section'],
        'section.text' => ['string', 'section'],
        'section.position' => ['int', 'section'],
        'theme.slug' => ['string', 'any'],
        'theme.preset' => ['string', 'any'],
    ];

    /** `t.<key>` variables: interface strings of the package (`strings.json`), validated against its own keys. */
    public const STRING_KEY = '/^[a-z][a-zA-Z0-9]{0,31}$/';

    public const FILTERS = [
        'string' => ['upper', 'lower', 'capitalize'],
        'date' => ['long', 'short', 'weekday', 'weekday_short', 'day', 'month', 'month_short', 'year', 'upper_month', 'time'],
        'int' => [],
    ];

    /**
     * Declarative behaviors. The renderer implements them, honours prefers-reduced-motion (static final state) and
     * never lets the package run code. `exclusive` groups cannot share an element; `forbidQ` = no `<q-*>` inside.
     */
    public const BEHAVIORS = [
        'data-reveal' => ['values' => ['fade', 'rise', 'zoom', 'slide-left', 'slide-right'], 'group' => 'motion', 'forbidQ' => false],
        'data-reveal-delay' => ['values' => ['0', '100', '200', '300', '400', '600', '800'], 'requires' => 'data-reveal'],
        'data-parallax' => ['values' => ['subtle', 'soft', 'medium'], 'group' => 'motion', 'forbidQ' => true, 'tags' => ['div', 'span', 'img', 'figure']],
        'data-carousel' => ['values' => ['snap'], 'tags' => ['ul', 'div'], 'forbidQ' => true],
        'data-carousel-controls' => ['values' => ['arrows', 'dots', 'none'], 'requires' => 'data-carousel'],
        'data-carousel-peek' => ['values' => ['on', 'off'], 'requires' => 'data-carousel'],
        // Cover entrance (validated by HtmlAstBuilder::entrance, not by the generic rules): the engine choreographs it.
        'data-entrance' => ['values' => self::ENTRANCES, 'entrance' => true],
        'data-entrance-role' => ['values' => self::ENTRANCE_ROLES, 'entrance' => true],
    ];

    /** Closed catalog of cover entrances (`data-entrance`). Add a name here and the app engine must implement it. */
    public const ENTRANCES = ['jardin', 'video'];

    /** Closed catalogs of `manifest.entrance.trigger`; the app engine implements every name. */
    public const TRIGGER_PLACEMENTS = ['bottom', 'center'];

    public const TRIGGER_MOTIONS = ['sway', 'float', 'pulse', 'none'];

    /** A scene trigger (`area`) has no art to move: only the breathing glow, or nothing. */
    public const TRIGGER_SCENE_MOTIONS = ['pulse', 'none'];

    /** Pieces an entrance choreographs (`data-entrance-role`); `ENTRANCE_UNIQUE_ROLES` may appear once per package. */
    public const ENTRANCE_ROLES = ['stage', 'title', 'phrase', 'eyebrow', 'accent', 'ambient', 'bits', 'curtain-left', 'curtain-right'];

    public const ENTRANCE_UNIQUE_ROLES = ['stage', 'title', 'curtain-left', 'curtain-right'];

    public const ENTRANCE_TAGS = ['div', 'section', 'header'];

    public const ENTRANCE_ROLE_TAGS = ['div', 'span', 'img', 'p', 'h1', 'h2', 'picture'];

    public static function filtersFor(string $varType): array
    {
        return self::FILTERS[$varType] ?? [];
    }
}
