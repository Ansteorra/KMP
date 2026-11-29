<?php
declare(strict_types=1);

namespace App\View\Helper;

use App\KMP\TimezoneHelper as TzHelper;
use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\I18n\I18n;
use Cake\View\Helper;
use DateTimeInterface;
use IntlDateFormatter;
use Locale;

/**
 * Timezone View Helper for template-friendly datetime formatting.
 *
 * Provides wrappers for timezone conversion and display methods:
 * format(), date(), time(), forInput(), range(), smartRange(),
 * getUserTimezone(), getAbbreviation().
 *
 * Integrates with \App\KMP\TimezoneHelper service for actual conversions.
 *
 * @property \Cake\View\Helper\FormHelper $Form
 * @see \App\KMP\TimezoneHelper Core timezone conversion logic
 */
class TimezoneHelper extends Helper
{
    /**
     * Helpers used by this helper
     *
     * @var array<string>
     */
    protected array $helpers = [];

    /**
     * Current user/member for timezone resolution
     *
     * @var mixed Member entity, identity, array, or null
     */
    protected mixed $currentUser = null;

    /**
     * Initialize helper
     *
     * @param array $config Configuration options
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        // Try to get current user from view
        $this->currentUser = $this->getView()->get('currentUser') ??
            $this->getView()->get('identity');
    }

    /**
     * Format a datetime in the viewer's timezone.
     *
     * This method accepts a flexible argument list so older call signatures are still supported.
     * You may pass arguments in any order and by type they will be assigned as follows:
     *
     * - `string` → Custom PHP date format string (e.g., `'Y-m-d H:i'`)
     * - `bool` → Whether to append timezone abbreviation
     * - `\App\Model\Entity\Member` → Member context for timezone resolution
     * - `\App\Model\Entity\Gathering` → Gathering context for timezone resolution
     * - `int` (IntlDateFormatter constant) → Date/time style for localized formatting
     * - `array` → Options array with any of the keys: `format`, `includeTimezone`, `member`,
     * `gathering`, `intlDateFormat`, `intlTimeFormat`
     *
     * Examples:
     * ```php
     * $this->Timezone->format($datetime); // default display format
     * $this->Timezone->format($datetime, true); // include timezone abbreviation
     * $this->Timezone->format($datetime, $member, 'Y-m-d'); // member context + format string
     * $this->Timezone->format($datetime, $gathering, 'M j, Y'); // gathering context + format
     * $this->Timezone->format($datetime, null, null, IntlDateFormatter::SHORT, IntlDateFormatter::SHORT);
     * ```
     *
     * @param \Cake\I18n\DateTime|\Cake\I18n\FrozenTime|string|null $datetime UTC datetime/value to format
     * @param mixed ...$args Additional context/formatting options
     * @return string
     */
    public function format($datetime, ...$args): string
    {
        if ($datetime === null) {
            return '';
        }

        $format = null;
        $includeTimezone = false;
        $member = null;
        $gathering = null;
        $intlDateFormat = null;
        $intlTimeFormat = null;

        foreach ($args as $arg) {
            if ($arg === null) {
                continue;
            }

            if (is_bool($arg)) {
                $includeTimezone = $arg;
                continue;
            }

            if (is_int($arg)) {
                if ($intlDateFormat === null) {
                    $intlDateFormat = $arg;
                    continue;
                }

                if ($intlTimeFormat === null) {
                    $intlTimeFormat = $arg;
                    continue;
                }
            }

            if ($this->isGatheringContext($arg)) {
                $gathering = $arg;
                continue;
            }

            if ($this->isMemberContext($arg)) {
                $member = $arg;
                continue;
            }

            if (is_array($arg)) {
                if (isset($arg['format'])) {
                    $format = $arg['format'];
                }

                if (isset($arg['includeTimezone'])) {
                    $includeTimezone = (bool)$arg['includeTimezone'];
                }

                if (isset($arg['member'])) {
                    $member = $arg['member'];
                }

                if (isset($arg['gathering'])) {
                    $gathering = $arg['gathering'];
                }

                if (isset($arg['intlDateFormat'])) {
                    $intlDateFormat = $arg['intlDateFormat'];
                }

                if (isset($arg['intlTimeFormat'])) {
                    $intlTimeFormat = $arg['intlTimeFormat'];
                }

                continue;
            }

            if (is_string($arg)) {
                $format = $arg;
            }
        }

        $member = $member ?? $this->currentUser;

        $converted = TzHelper::toUserTimezone($datetime, $member, null, $gathering);

        if ($intlDateFormat !== null || $intlTimeFormat !== null) {
            $locale = $this->getView()
                ->getRequest()?->getAttribute('locale') ?? I18n::getLocale() ?? Locale::getDefault();
            $formatter = new IntlDateFormatter(
                $locale,
                $intlDateFormat ?? IntlDateFormatter::FULL,
                $intlTimeFormat ?? IntlDateFormatter::NONE,
                $converted->getTimezone()->getName(),
            );
            $formatted = $formatter->format($converted);
        } else {
            $format = $format ?? TzHelper::DISPLAY_DATETIME_FORMAT;
            $formatted = $converted->format($format);
        }

        if ($includeTimezone) {
            $timezone = $gathering !== null
                ? TzHelper::getGatheringTimezone($gathering, $member)
                : TzHelper::getUserTimezone($member);
            $abbr = TzHelper::getTimezoneAbbreviation($converted, $timezone);
            if ($abbr !== '') {
                $formatted .= ' ' . $abbr;
            }
        }

        return $formatted;
    }

    /**
     * Determine if the provided context should be treated as a member reference.
     *
     * @param mixed $context Potential member context
     * @return bool
     */
    protected function isMemberContext(mixed $context): bool
    {
        if ($context instanceof Member) {
            return true;
        }

        if ($context instanceof EntityInterface && $context->getSource() === 'Members') {
            return true;
        }

        return false;
    }

    /**
     * Determine if the provided context should be treated as a gathering reference.
     *
     * @param mixed $context Potential gathering context
     * @return bool
     */
    protected function isGatheringContext(mixed $context): bool
    {
        if ($context instanceof Gathering) {
            return true;
        }

        if ($context instanceof EntityInterface && $context->getSource() === 'Gatherings') {
            return true;
        }

        return false;
    }

    /**
     * Format date only (no time)
     *
     * @param \Cake\I18n\DateTime|string|null $datetime UTC datetime to format
     * @param string|null $format PHP date format (null = default)
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @param \App\Model\Entity\Gathering|array|null $gathering Gathering for event timezone priority
     * @return string Formatted date string
     */
    public function date($datetime, ?string $format = null, $member = null, $gathering = null): string
    {
        if ($datetime === null) {
            return '';
        }

        $member = $member ?? $this->currentUser;
        $format = $format ?? TzHelper::DISPLAY_DATE_FORMAT;

        $converted = TzHelper::toUserTimezone($datetime, $member, null, $gathering);

        return TzHelper::formatDate($converted, $format);
    }

    /**
     * Format time only (no date)
     *
     * @param \Cake\I18n\DateTime|string|null $datetime UTC datetime to format
     * @param string|null $format PHP time format (null = default)
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @param \App\Model\Entity\Gathering|array|null $gathering Gathering for event timezone priority
     * @return string Formatted time string
     */
    public function time($datetime, ?string $format = null, $member = null, $gathering = null): string
    {
        if ($datetime === null) {
            return '';
        }

        $member = $member ?? $this->currentUser;
        $format = $format ?? TzHelper::DISPLAY_TIME_FORMAT;

        $converted = TzHelper::toUserTimezone($datetime, $member, null, $gathering);

        return TzHelper::formatTime($converted, $format);
    }

    /**
     * Format datetime for form input (datetime-local format)
     *
     * Converts UTC to user's timezone (or gathering's timezone) in HTML5 datetime-local format (Y-m-d\TH:i)
     *
     * @param \Cake\I18n\DateTime|string|null $datetime UTC datetime
     * @param string|null $format Format string (default: Y-m-d\TH:i for datetime-local)
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @param \App\Model\Entity\Gathering|array|null $gathering Gathering for event timezone priority
     * @return string Formatted datetime for input field
     */
    public function forInput($datetime, ?string $format = null, $member = null, $gathering = null): string
    {
        if ($datetime === null) {
            return '';
        }

        $member = $member ?? $this->currentUser;
        $format = $format ?? 'Y-m-d\TH:i'; // HTML5 datetime-local format

        $converted = TzHelper::toUserTimezone($datetime, $member, null, $gathering);

        return $converted->format($format);
    }

    /**
     * Format a date range
     *
     * @param \Cake\I18n\DateTime|string|null $start Start datetime
     * @param \Cake\I18n\DateTime|string|null $end End datetime
     * @param string $separator Separator between dates (default: " - ")
     * @param string|null $format Format string for each date
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @return string Formatted date range
     */
    public function range(
        $start,
        $end,
        string $separator = ' - ',
        ?string $format = null,
        $member = null,
    ): string {
        if ($start === null && $end === null) {
            return '';
        }

        $member = $member ?? $this->currentUser;
        $format = $format ?? TzHelper::DISPLAY_DATETIME_FORMAT;

        $startFormatted = $start ? TzHelper::formatForDisplay($start, $member, $format) : '';
        $endFormatted = $end ? TzHelper::formatForDisplay($end, $member, $format) : '';

        if ($startFormatted && $endFormatted) {
            return $startFormatted . $separator . $endFormatted;
        }

        return $startFormatted ?: $endFormatted;
    }

    /**
     * Smart date range formatting
     *
     * If same day: "March 15, 2025 9:00 AM - 5:00 PM"
     * If different days: "March 15, 2025 - March 17, 2025"
     *
     * @param \Cake\I18n\DateTime|string|null $start Start datetime
     * @param \Cake\I18n\DateTime|string|null $end End datetime
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @return string Smart formatted date range
     */
    public function smartRange($start, $end, $member = null): string
    {
        if ($start === null || $end === null) {
            return $this->format($start ?? $end, null, false, $member);
        }

        $member = $member ?? $this->currentUser;

        // Convert both to user timezone
        $startConverted = TzHelper::toUserTimezone($start, $member);
        $endConverted = TzHelper::toUserTimezone($end, $member);

        // Check if same day
        if ($startConverted->format('Y-m-d') === $endConverted->format('Y-m-d')) {
            // Same day: show full date with time range
            return sprintf(
                '%s %s - %s',
                $startConverted->format(TzHelper::DISPLAY_DATE_FORMAT),
                $startConverted->format(TzHelper::DISPLAY_TIME_FORMAT),
                $endConverted->format(TzHelper::DISPLAY_TIME_FORMAT),
            );
        } else {
            // Different days: show date range only
            return sprintf(
                '%s - %s',
                $startConverted->format(TzHelper::DISPLAY_DATE_FORMAT),
                $endConverted->format(TzHelper::DISPLAY_DATE_FORMAT),
            );
        }
    }

    /**
     * Get the current user's timezone
     *
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @return string Timezone identifier (e.g., "America/Chicago")
     */
    public function getUserTimezone($member = null): string
    {
        $member = $member ?? $this->currentUser;

        return TzHelper::getUserTimezone($member);
    }

    /**
     * Get timezone abbreviation for current user or specific timezone
     *
     * @param \Cake\I18n\DateTime|\Cake\I18n\Date|string|null $datetime Datetime for DST calculation (null = now)
     * @param string|null $timezone Specific timezone identifier (null = use member/user timezone)
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @return string Timezone abbreviation (e.g., "CDT", "EST")
     */
    public function getAbbreviation($datetime = null, ?string $timezone = null, $member = null): string
    {
        // Convert Date to DateTime if needed
        if ($datetime instanceof Date) {
            $datetime = new DateTime($datetime->format('Y-m-d') . ' 12:00:00');
        } elseif (is_string($datetime)) {
            $datetime = new DateTime($datetime);
        } elseif ($datetime === null) {
            $datetime = DateTime::now();
        }

        // If timezone is provided directly, use it
        if ($timezone !== null) {
            return TzHelper::getTimezoneAbbreviation($datetime, $timezone);
        }

        // Otherwise, use member's timezone
        $member = $member ?? $this->currentUser;
        $timezone = TzHelper::getUserTimezone($member);

        return TzHelper::getTimezoneAbbreviation($datetime, $timezone);
    }

    /**
     * Get timezone offset in hours
     *
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @param \Cake\I18n\DateTime|null $datetime Datetime for DST calculation (null = now)
     * @return float Offset in hours (e.g., -6.0 for CST, -5.0 for CDT)
     */
    public function getOffset($member = null, ?DateTime $datetime = null): float
    {
        $member = $member ?? $this->currentUser;
        $timezone = TzHelper::getUserTimezone($member);
        $datetime = $datetime ?? DateTime::now();

        return TzHelper::getTimezoneOffset($timezone, $datetime);
    }

    /**
     * Display a timezone notice for the user
     *
     * Outputs a small notice showing the user which timezone is being used
     *
     * @param string $class CSS class for the notice
     * @param \App\Model\Entity\Member|array|null $member Specific member (null = current user)
     * @return string HTML for timezone notice
     */
    public function notice(string $class = 'text-muted small', $member = null): string
    {
        $member = $member ?? $this->currentUser;
        $timezone = TzHelper::getUserTimezone($member);
        $abbr = $this->getAbbreviation(null, $timezone, $member);

        return sprintf(
            '<div class="%s"><kmp-icon name="clock"  aria-hidden="true"></kmp-icon> Times shown in %s (%s)</div>',
            h($class),
            h($timezone),
            h($abbr),
        );
    }

    /**
     * Create a timezone selector dropdown for forms
     *
     * @param bool $commonOnly Show only common timezones (default: true)
     * @return array Options array for Form->control()
     */
    public function getTimezoneOptions(bool $commonOnly = true): array
    {
        if ($commonOnly) {
            return TzHelper::getCommonTimezones();
        }

        return TzHelper::getTimezoneList();
    }

    /**
     * Quarter-hour time choices keyed by 24-hour `HH:MM` value.
     *
     * @param string|null $retain Existing off-quarter `HH:MM` value to keep selectable
     * @return array<string, string>
     */
    public function quarterHourOptions(?string $retain = null): array
    {
        $times = [];
        for ($minutes = 0; $minutes < 1440; $minutes += 15) {
            $times[sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60)] = $this->timeOptionLabel($minutes);
        }
        $validRetain = $retain !== null && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $retain, $parts);
        if ($validRetain && !isset($times[$retain])) {
            $times[$retain] = $this->timeOptionLabel((int)$parts[1] * 60 + (int)$parts[2]);
            ksort($times);
        }

        return $times;
    }

    /**
     * Split a datetime-local value or date object into `date` and `time` input parts.
     *
     * @param mixed $value `Y-m-d\TH:i` string, `Y-m-d H:i[:s]` string, or DateTimeInterface
     * @return array{date: string, time: string}
     */
    public function dateTimeInputParts(mixed $value): array
    {
        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d\TH:i');
        }
        $value = is_string($value) ? str_replace(' ', 'T', trim($value)) : '';
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/', $value, $parts)) {
            return ['date' => '', 'time' => ''];
        }

        return ['date' => $parts[1], 'time' => $parts[2]];
    }

    /**
     * Display label for a time of day, such as `9:15 AM`.
     *
     * @param int $minutes Minutes after midnight
     * @return string
     */
    public function timeOptionLabel(int $minutes): string
    {
        $hour = intdiv($minutes, 60);

        return sprintf('%d:%02d %s', $hour % 12 ?: 12, $minutes % 60, $hour < 12 ? 'AM' : 'PM');
    }
}
