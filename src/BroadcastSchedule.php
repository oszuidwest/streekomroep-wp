<?php

namespace Streekomroep;

use Carbon\Carbon;
use DateTime;
use DateTimeImmutable;
use Timber\Timber;

class BroadcastSchedule
{
    /** Retry interval when no current slot supplies a refresh boundary. */
    private const int REFRESH_FALLBACK = 30;

    private const string TV_SCHEDULE_CACHE_PREFIX = 'zw_tv_schedule_';

    private const string TV_SCHEDULE_VERSION = 'zw_tv_schedule_version';

    private static ?string $cacheVersion = null;

    /** Prefix for ACF's tv_week option keys. */
    public const string OPTION_PREFIX = 'options_tv_week';

    /** @var BroadcastDay[] */
    public $days;

    /** @var RadioBroadcast[]|null */
    private $radioBroadcasts = null;

    public function __construct()
    {
        $this->days = [];

        $scheduleStart = new DateTime('now', wp_timezone());
        $scheduleStart->setTime(0, 0);
        $scheduleEnd = clone $scheduleStart;
        $scheduleEnd->add(new \DateInterval('P6D'));

        $tvWeeks = self::getTvWeeks();

        // Prime all referenced shows before Timber hydration.
        $showIds = [];
        foreach ($tvWeeks as $week) {
            foreach ($week['shows'] as $entry) {
                if ($entry['show']) {
                    $showIds[$entry['show']] = true;
                }
            }
        }

        $tvShows = [];
        if ($showIds) {
            _prime_post_caches(array_keys($showIds), false, true);
            foreach (array_keys($showIds) as $showId) {
                $show = get_post($showId);
                if (!$show || $show->post_type !== 'tv' || $show->post_status !== 'publish') {
                    continue;
                }

                $tvShows[$showId] = Timber::get_post($show);
            }
        }

        foreach ($tvWeeks as $week) {
            $start = DateTime::createFromFormat('Y-m-d', $week['start'], wp_timezone());
            if ($start === false) {
                continue;
            }
            $start->setTime(0, 0);
            if ($start < $scheduleStart) {
                $start = $scheduleStart;
            }
            $end = DateTime::createFromFormat('Y-m-d', $week['eind'], wp_timezone());
            if ($end === false) {
                continue;
            }
            $end->setTime(0, 0);
            if ($end > $scheduleEnd) {
                $end = $scheduleEnd;
            }

            $date = clone $start;
            while ($date <= $end) {
                $day = $this->getBroadcastDay($date);
                $dayname = $day->getName();

                foreach ($week['shows'] as $entry) {
                    if ($entry['dag'] !== $dayname) {
                        continue;
                    }

                    $name = $entry['naam_override'];
                    $show = $entry['show'] ? ($tvShows[$entry['show']] ?? null) : null;

                    // Override-only rows are valid for generic schedule entries such as reruns.
                    if (!$show && $name === '') {
                        continue;
                    }

                    $day->addTelevision(new TelevisionBroadcast($show, $name !== '' ? $name : $show->post_title, $entry['starttijden']));
                }

                $date->add(new \DateInterval('P1D'));
            }
        }

        $showRules = [];
        foreach (self::radioShows() as $show) {
            $rules = $show->schedule();
            if ($rules) {
                $showRules[] = [$show, $rules];
            }
        }

        $date = clone $scheduleStart;
        while ($date <= $scheduleEnd) {
            // Ensure all seven days exist, including days without configured broadcasts.
            $day = $this->getBroadcastDay($date);
            $date->add(new \DateInterval('P1D'));
        }

        foreach ($this->days as $day) {
            $dayname = $day->getName();
            foreach ($showRules as [$show, $rules]) {
                foreach ($rules as $rule) {
                    if (!in_array($dayname, $rule['fm_show_dagen'])) {
                        continue;
                    }

                    $start = new Carbon($day->date)->setTimeFromTimeString($rule['fm_show_starttijd']);
                    $end = RadioBroadcast::ruleEnd(new Carbon($day->date), $rule['fm_show_eindtijd']);
                    $day->addRadio(new RadioBroadcast($show, $start, $end));
                }
            }
        }

        $fillerTitle = get_field('radio_geen_programma_naam', 'option') ?: 'Non-stop';
        foreach ($this->days as $day) {
            $time = new Carbon($day->date)->setTime(0, 0, 0);
            $newBroadcasts = [];
            foreach ($day->radio as $broadcast) {
                if ($broadcast->start > $time) {
                    $newBroadcasts[] = new RadioBroadcast($fillerTitle, $time, $broadcast->start);
                }
                // Keep the latest time reached: rules can overlap, and a rule past midnight has its end before its start.
                $time = max($time, $broadcast->start, $broadcast->end);
            }

            if ($time->isSameDay($day->date) && !$time->isEndOfDay()) {
                $newBroadcasts[] = new RadioBroadcast($fillerTitle, $time, $time->copy()->endOfDay());
            }

            foreach ($newBroadcasts as $broadcast) {
                $day->addRadio($broadcast);
            }
        }

        // Normalize the schedule to today plus the next six calendar days.
        ksort($this->days);

        $today = new DateTime('now', wp_timezone());
        $today->setTime(0, 0);

        while (true) {
            $day = current($this->days);
            if ($day->date == $today) {
                break;
            }

            array_shift($this->days);
        }

        $this->days = array_slice($this->days, 0, 7);
    }

    /** Returns the published radio shows. WordPress answers the same query from its cache the second time. */
    public static function radioShows(): iterable
    {
        // Request published posts explicitly because the payload is cached
        // publicly and must not include private shows visible to an editor.
        return Timber::get_posts([
            'post_type' => 'fm',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'ignore_sticky_posts' => true,
        ]);
    }

    /**
     * Returns cached tv_week rows as scalars.
     *
     * @return array{start: string, eind: string, shows: array{dag: string, show: ?int, naam_override: string, starttijden: string}[]}[]
     */
    private static function getTvWeeks(): array
    {
        $cacheKey = self::TV_SCHEDULE_CACHE_PREFIX . self::cacheVersion();
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $weeks = [];
        foreach (zw_acf_rows(get_field('tv_week', 'option')) as $week) {
            $start = $week['tv_week_start'] ?? null;
            $eind = $week['tv_week_eind'] ?? null;

            if (!is_string($start) || !is_string($eind)) {
                continue;
            }

            $shows = [];
            foreach (zw_acf_rows($week['tv_week_shows'] ?? null) as $entry) {
                $shows[] = [
                    'dag' => is_string($entry['dag'] ?? null) ? $entry['dag'] : '',
                    'show' => ($entry['show'] ?? null) instanceof \WP_Post ? $entry['show']->ID : null,
                    'naam_override' => is_string($entry['naam_override'] ?? null) ? trim($entry['naam_override']) : '',
                    'starttijden' => is_string($entry['starttijden'] ?? null) ? $entry['starttijden'] : '',
                ];
            }

            $weeks[] = ['start' => $start, 'eind' => $eind, 'shows' => $shows];
        }

        set_transient($cacheKey, $weeks, HOUR_IN_SECONDS);
        return $weeks;
    }

    public static function invalidateCache(): void
    {
        self::$cacheVersion = (string) microtime(true);
        set_transient(self::TV_SCHEDULE_VERSION, self::$cacheVersion, 0);
    }

    private static function cacheVersion(): string
    {
        if (self::$cacheVersion !== null) {
            return self::$cacheVersion;
        }

        $version = get_transient(self::TV_SCHEDULE_VERSION);
        return self::$cacheVersion = is_string($version) && $version !== '' ? $version : '0';
    }

    private function getBroadcastDay(DateTime $date)
    {
        $format = $date->format('Y-m-d');
        $this->days[$format] ??= new BroadcastDay(DateTimeImmutable::createFromMutable($date));
        return $this->days[$format];
    }

    private function getRadioBroadcasts()
    {
        return $this->radioBroadcasts ??= array_merge(...array_column($this->days, 'radio'));
    }

    public function getNextRadioBroadcast(?RadioBroadcast $after = null)
    {
        $broadcasts = $this->getRadioBroadcasts();
        $index = array_search($after ?: $this->getCurrentRadioBroadcast(), $broadcasts, true);
        return $index === false ? null : ($broadcasts[$index + 1] ?? null);
    }

    /**
     * Returns upcoming programmed broadcasts without filler.
     *
     * @return RadioBroadcast[]
     */
    public function getUpcomingRadioBroadcasts(int $limit)
    {
        $now = Carbon::now(wp_timezone());
        $upcoming = [];

        // Direct appends preserve JSON list semantics.
        foreach ($this->getRadioBroadcasts() as $broadcast) {
            if (count($upcoming) === $limit) {
                break;
            }

            if ($broadcast->show && $broadcast->start->isAfter($now)) {
                $upcoming[] = $broadcast;
            }
        }

        return $upcoming;
    }

    public static function refreshAfter(?int $endTimestamp): int
    {
        if (!$endTimestamp) {
            return self::REFRESH_FALLBACK;
        }

        return max(1, $endTimestamp - time());
    }

    /**
     * Uses the caller's slot so crossing a boundary between lookups cannot extend stale data
     * through the following slot.
     */
    public function getRefreshAfter(?RadioBroadcast $current): int
    {
        return self::refreshAfter($current?->end->getTimestamp());
    }

    /** Returns the broadcast after this show's current or next slot. */
    public function getFollowingRadioBroadcast(int $showId)
    {
        $now = Carbon::now(wp_timezone());
        $broadcasts = $this->getRadioBroadcasts();
        $selected = null;

        foreach ($broadcasts as $broadcast) {
            if ($broadcast->show && $broadcast->show->ID == $showId) {
                $selected = $broadcast;
                if ($broadcast->end->isAfter($now)) {
                    break;
                }
            }
        }

        $index = array_search($selected, $broadcasts, true);
        return $index === false ? null : ($broadcasts[$index + 1] ?? null);
    }

    public function getCurrentRadioBroadcast()
    {
        $now = Carbon::now(wp_timezone());

        foreach ($this->getToday()->radio as $broadcast) {
            if ($now->isBetween($broadcast->start, $broadcast->end)) {
                return $broadcast;
            }
        }

        return null;
    }

    public function getToday()
    {
        return $this->getBroadcastDay(new DateTime('now', wp_timezone()));
    }

    public function getTomorrow()
    {
        return $this->getBroadcastDay(new DateTime('tomorrow', wp_timezone()));
    }
}
