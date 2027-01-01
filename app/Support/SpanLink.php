<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Span;

/**
 * Single source for span text-link classes.
 *
 * Colour follows the span in the href. Add a new state style in CSS
 * against the class returned here.
 */
final class SpanLink
{
    public const BASE_CLASS = 'span-link';

    public const DEFAULT_STATE_CLASS = 'span-link--complete';

    public const PROMPT_CLASS = 'span-link--prompt';

    /** @var array<string, string> */
    private const STATE_CLASSES = [
        'placeholder' => 'span-link--placeholder',
        'draft' => 'span-link--draft',
        'complete' => 'span-link--complete',
        'published' => 'span-link--complete',
    ];

    /** Colour classes that would fight the shared state rule. */
    private const COLOUR_CLASSES = [
        'text-placeholder',
        'text-muted',
        'text-body',
        'text-primary',
        'text-secondary',
        'text-success',
        'text-danger',
        'text-warning',
        'text-info',
        'text-dark',
        'text-white',
        'text-person',
        'text-organisation',
        'text-place',
        'text-event',
        'text-band',
        'text-role',
        'text-thing',
        'text-connection',
        'link-primary',
        'link-secondary',
    ];

    /**
     * @return array<string, string>
     */
    public static function forClient(): array
    {
        return self::STATE_CLASSES + ['_default' => self::DEFAULT_STATE_CLASS];
    }

    public static function stateClass(Span|array|string|null $spanOrState): string
    {
        $state = self::stateFrom($spanOrState);

        return self::STATE_CLASSES[$state] ?? self::DEFAULT_STATE_CLASS;
    }

    public static function promptClasses(string $extra = ''): string
    {
        $parts = [self::BASE_CLASS, self::PROMPT_CLASS];

        foreach (preg_split('/\s+/', trim($extra)) ?: [] as $class) {
            if ($class === '' || in_array($class, $parts, true) || in_array($class, self::COLOUR_CLASSES, true)) {
                continue;
            }

            $parts[] = $class;
        }

        return implode(' ', $parts);
    }

    public static function classes(Span|array|string|null $spanOrState, string $extra = ''): string
    {
        $parts = [self::BASE_CLASS, self::stateClass($spanOrState)];

        foreach (preg_split('/\s+/', trim($extra)) ?: [] as $class) {
            if ($class === '' || in_array($class, $parts, true) || in_array($class, self::COLOUR_CLASSES, true)) {
                continue;
            }

            $parts[] = $class;
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, scalar|null>  $attributes
     */
    public static function html(
        Span $span,
        ?string $label = null,
        string $extraClass = 'text-decoration-none',
        ?string $href = null,
        array $attributes = []
    ): string {
        $href ??= route('spans.show', $span);
        $label ??= $span->name;

        $attrs = '';
        foreach ($attributes as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }

            $attrs .= ' '.e((string) $name).'="'.e((string) $value).'"';
        }

        return '<a href="'.e($href).'" class="'.e(self::classes($span, $extraClass)).'"'.$attrs.'>'.e($label).'</a>';
    }

    private static function stateFrom(Span|array|string|null $spanOrState): ?string
    {
        if ($spanOrState instanceof Span) {
            return $spanOrState->state;
        }

        if (is_array($spanOrState)) {
            $state = $spanOrState['state'] ?? null;

            return is_string($state) ? $state : null;
        }

        return $spanOrState;
    }
}
