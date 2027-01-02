<?php

declare(strict_types=1);

namespace OpenMapsight\pulpdatexenergy;

/**
 * Standard AFIR DATEX II EV connector labels, power formatting, and power-bucket tagging.
 */
final class DatexEnergyConnectors
{
    /** @var array<string, string> */
    public const CONNECTOR_LABELS_DE = [
        'iec62196T2' => 'AC Typ2',
        'iec62196T2COMBO' => 'DC CCS Typ2',
        'chademo' => 'DC CHAdeMO',
        'domesticE' => 'AC Schuko',
        'domesticF' => 'AC Schuko',
        'iec62196T1' => 'AC Typ1',
        'iec62196T1COMBO' => 'DC CCS Typ1',
        'teslaR' => 'Tesla',
        'teslaS' => 'Tesla',
    ];

    /** @var array<string, string> */
    public const CONNECTOR_LABELS_EN = [
        'iec62196T2' => 'AC Type 2',
        'iec62196T2COMBO' => 'DC CCS Type 2',
        'chademo' => 'DC CHAdeMO',
        'domesticE' => 'AC Domestic E',
        'domesticF' => 'AC Schuko',
        'iec62196T1' => 'AC Type 1',
        'iec62196T1COMBO' => 'DC CCS Type 1',
        'teslaR' => 'Tesla',
        'teslaS' => 'Tesla',
    ];

    /**
     * Default power filter buckets (ordered low → high).
     * Each bucket matches `$kw < maxExclusive`, or all remaining values when `maxExclusive` is omitted.
     *
     * @var list<array{maxExclusive?: float, label: string}>
     */
    public const DEFAULT_POWER_BUCKETS = [
        ['maxExclusive' => 11.0, 'label' => '3,7 kW'],
        ['maxExclusive' => 20.0, 'label' => '11 kW'],
        ['maxExclusive' => 49.0, 'label' => '20 kW+'],
        ['maxExclusive' => 100.0, 'label' => '50 kW+'],
        ['maxExclusive' => 200.0, 'label' => '100 kW+'],
        ['maxExclusive' => 300.0, 'label' => '200 kW+'],
        ['maxExclusive' => 350.0, 'label' => '300 kW'],
        ['label' => '350 kW'],
    ];

    /**
     * Translate a standard DATEX II connector code into a human-readable label.
     *
     * @param array<string, string> $overrides
     */
    public static function connectorLabel(string $code, string $lang = 'de', array $overrides = []): string
    {
        if (isset($overrides[$code])) {
            return $overrides[$code];
        }

        $map = strtolower($lang) === 'en' ? self::CONNECTOR_LABELS_EN : self::CONNECTOR_LABELS_DE;

        return $map[$code] ?? $code;
    }

    /**
     * Format a power rating in watts as a kW label (e.g. `22000` => `"22 kW"`, `3700` => `"3,7 kW"`).
     */
    public static function wattsToKwLabel(int|float $watts, string $decimalSeparator = ','): string
    {
        return self::kwToLabel($watts / 1000, $decimalSeparator);
    }

    /**
     * Format a power rating in kW with at most one decimal place.
     */
    public static function kwToLabel(float $kw, string $decimalSeparator = ','): string
    {
        if ($kw < 0) {
            $kw = 0.0;
        }

        $tenths = (int) round($kw * 10);
        if ($tenths % 10 === 0) {
            return ((string) intdiv($tenths, 10)) . ' kW';
        }

        return number_format($tenths / 10, 1, $decimalSeparator, '') . ' kW';
    }

    /**
     * Parse a power label such as `"22 kW"`, `"3,7 kW"`, or `"150 kW"` into float kW (`0.0` if invalid).
     */
    public static function kwFromLabel(string $label): float
    {
        if (preg_match('/(\d+(?:[.,]\d+)?)/', $label, $match) !== 1) {
            return 0.0;
        }

        return (float) str_replace(',', '.', $match[1]);
    }

    /**
     * Map a kW value into a power filter bucket label.
     *
     * @param ?list<array{maxExclusive?: float, label: string}> $buckets
     */
    public static function powerBucket(float $kw, ?array $buckets = null): string
    {
        $defs = $buckets ?? self::DEFAULT_POWER_BUCKETS;
        foreach ($defs as $bucket) {
            if (!isset($bucket['maxExclusive']) || $kw < $bucket['maxExclusive']) {
                return $bucket['label'];
            }
        }

        return $defs !== [] ? $defs[array_key_last($defs)]['label'] : self::kwToLabel($kw);
    }

    /**
     * Derive ordered, deduplicated power bucket tags from raw power labels (ignoring `+` bucket strings).
     *
     * @param list<string> $powerLabels
     * @param ?list<array{maxExclusive?: float, label: string}> $buckets
     * @return list<string>
     */
    public static function powerTagsFromLabels(array $powerLabels, ?array $buckets = null): array
    {
        $defs = $buckets ?? self::DEFAULT_POWER_BUCKETS;
        $seen = [];
        foreach ($powerLabels as $label) {
            if (!is_string($label) || $label === '' || str_contains($label, '+')) {
                continue;
            }
            $kw = self::kwFromLabel($label);
            if ($kw <= 0) {
                continue;
            }
            $seen[self::powerBucket($kw, $defs)] = true;
        }

        $ordered = [];
        foreach ($defs as $bucket) {
            $tag = $bucket['label'];
            if (isset($seen[$tag]) && !in_array($tag, $ordered, true)) {
                $ordered[] = $tag;
            }
        }

        return $ordered;
    }
}
