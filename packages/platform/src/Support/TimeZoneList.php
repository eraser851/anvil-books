<?php

namespace Anvil\Platform\Support;

use Anvil\Core\Clock;

/**
 * The time zones offered in Settings > General and on the setup wizard's
 * organization step: every zone PHP itself knows (so the list is never out of
 * step with what the clock can use), as cities grouped by region.
 *
 * A zone's own name is its value ("America/Chicago"). What a person reads is the
 * city, with the zone's everyday name where it has a well-known one ("Chicago
 * (Central Time)"), and a place after the city where PHP's name has three parts
 * ("Knox, Indiana").
 */
final class TimeZoneList
{
    /** The regions PHP's names start with, in the order they are listed, with their headings. */
    private const REGIONS = [
        'America' => 'North and South America',
        'Europe' => 'Europe',
        'Africa' => 'Africa',
        'Asia' => 'Asia',
        'Australia' => 'Australia',
        'Pacific' => 'Pacific Ocean',
        'Atlantic' => 'Atlantic Ocean',
        'Indian' => 'Indian Ocean',
        'Antarctica' => 'Antarctica',
        'Arctic' => 'Arctic',
    ];

    private const OTHER = 'Other';

    /** The everyday names people know a zone by, where there is one. */
    private const EVERYDAY = [
        'America/New_York' => 'Eastern Time',
        'America/Detroit' => 'Eastern Time',
        'America/Toronto' => 'Eastern Time',
        'America/Chicago' => 'Central Time',
        'America/Winnipeg' => 'Central Time',
        'America/Denver' => 'Mountain Time',
        'America/Edmonton' => 'Mountain Time',
        'America/Phoenix' => 'Mountain Time, no daylight saving',
        'America/Los_Angeles' => 'Pacific Time',
        'America/Vancouver' => 'Pacific Time',
        'America/Anchorage' => 'Alaska Time',
        'America/Halifax' => 'Atlantic Time',
        'America/St_Johns' => 'Newfoundland Time',
        'Pacific/Honolulu' => 'Hawaii Time',
    ];

    /**
     * The list, as headings with their zones: heading => [zone name => label],
     * each group in the order of its labels.
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        $groups = array_fill_keys([...array_values(self::REGIONS), self::OTHER], []);

        foreach (Clock::zones() as $zone) {
            $region = strstr($zone, '/', true);
            $heading = $region === false ? self::OTHER : (self::REGIONS[$region] ?? self::OTHER);

            $groups[$heading][$zone] = self::label($zone);
        }

        foreach ($groups as &$zones) {
            asort($zones, SORT_NATURAL | SORT_FLAG_CASE);
        }

        unset($zones);

        return array_filter($groups, static fn (array $zones): bool => $zones !== []);
    }

    /** What a person reads for a zone: "Chicago (Central Time)", "Knox, Indiana", "London". */
    public static function label(string $zone): string
    {
        if ($zone === Clock::DEFAULT_ZONE) {
            // Short enough to be read whole in the list on the narrowest phone.
            return 'Universal Time (UTC)';
        }

        $parts = array_map(static fn (string $part): string => str_replace('_', ' ', $part), explode('/', $zone));
        $city = (string) array_pop($parts);

        // "America/Indiana/Knox": the place between the region and the city says which Knox.
        if (count($parts) > 1) {
            $city .= ', '.end($parts);
        }

        return isset(self::EVERYDAY[$zone]) ? $city.' ('.self::EVERYDAY[$zone].')' : $city;
    }
}
