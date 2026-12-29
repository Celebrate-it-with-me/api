<?php

namespace App\Support\TemplatePackage;

use Sabberworm\CSS\CSSList\Document;
use Sabberworm\CSS\OutputFormat;
use Sabberworm\CSS\Parser;
use Sabberworm\CSS\Renderable;
use Sabberworm\CSS\Settings;

/**
 * Does a package give the organizer's photo behind a section a veil? Lint only (warning `zone_bg_without_veil`): the
 * engine adds its own minimum veil on top, but a template that places a photo behind its text and declares nothing to tone
 * it down is almost always a design that will not read on a bright photo.
 *
 * The rule (documented for authors in docs/plans/section-photo-backgrounds-api-contract.md): a section with a background
 * picture (`<q-section-image mode="bg">`) has a veil when `theme.css` has, for that section,
 *   1. a custom property `--pkg-veil` or `--pkg-veil-*` declared anywhere (the token the engine's veil layer reads), or
 *   2. a rule whose selector names one of the `pkg-*` classes the section file uses (its own `::before` / `::after` included)
 *      and that paints a translucent layer: `background`, `background-image` or `background-color` with a gradient, or with
 *      a colour that has an alpha (`rgba()`, `hsla()`, `color-mix()`, `#rgba`, `#rrggbbaa`).
 */
final class VeilCheck
{
    /** @param list<string> $classes the `pkg-*` classes of the section file */
    public static function declared(?string $css, array $classes): bool
    {
        if ($css === null || trim($css) === '') {
            return false;
        }
        $document = self::parse($css);
        if ($document === null) {
            return false;
        }

        foreach ($document->getAllDeclarationBlocks() as $block) {
            $mine = false;
            foreach ($block->getSelectors() as $selector) {
                foreach ($classes as $class) {
                    if (preg_match('/\.' . preg_quote($class, '/') . '(?![A-Za-z0-9_-])/', $selector->getSelector()) === 1) {
                        $mine = true;
                    }
                }
            }
            foreach ($block->getDeclarations() as $declaration) {
                $name = strtolower($declaration->getPropertyName());
                if ($name === '--pkg-veil' || str_starts_with($name, '--pkg-veil-')) {
                    return true;
                }
                if ($mine && in_array($name, ['background', 'background-image', 'background-color'], true)
                    && self::translucent(self::render($declaration->getValue()))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Is the veil colour of the package fully transparent (`--pkg-veil` or `--pkg-veil-color` as `transparent`, alpha 0 or
     * `#rrggbb00`)? The engine's minimum veil would be switched off by it (warning `zone_veil_transparent`).
     */
    public static function transparent(?string $css): bool
    {
        $document = $css === null || trim($css) === '' ? null : self::parse($css);
        if ($document === null) {
            return false;
        }
        foreach ($document->getAllDeclarationBlocks() as $block) {
            foreach ($block->getDeclarations() as $declaration) {
                if (in_array(strtolower($declaration->getPropertyName()), ['--pkg-veil', '--pkg-veil-color'], true)
                    && preg_match('/^(?:transparent|(?:rgb|hsl)a?\([^)]*(?:,|\/)\s*0(?:\.0*)?%?\s*\)|#[0-9a-f]{3}0|#[0-9a-f]{6}00)$/', self::render($declaration->getValue())) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function parse(string $css): ?Document
    {
        try {
            return (new Parser($css, Settings::create()->withMultibyteSupport(true)))->parse();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function render(mixed $value): string
    {
        return trim(strtolower($value instanceof Renderable ? $value->render(OutputFormat::createCompact()) : (string) $value));
    }

    private static function translucent(string $value): bool
    {
        return preg_match('/(?:linear|radial|conic)-gradient\(|(?:rgba|hsla)\(|(?:rgb|hsl)\([^)]*\/|color-mix\(|#[0-9a-f]{4}(?![0-9a-f])|#[0-9a-f]{8}(?![0-9a-f])/', $value) === 1;
    }
}
