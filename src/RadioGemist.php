<?php

namespace Streekomroep;

use Carbon\Carbon;

/** Works out from the schedules which hourly recordings the audio logger should have. */
class RadioGemist
{
    /**
     * Returns the shows that were on air last, each with its latest recorded day, newest first.
     *
     * @return list<array{show: Post, date: Carbon, times: list<Carbon>}>
     */
    public static function latest(int $limit): array
    {
        $broadcasts = [];
        foreach (BroadcastSchedule::radioShows() as $show) {
            $day = self::days($show->schedule())->current();
            // The show page hides the recordings behind the password.
            if ($day && $show->post_password === '') {
                $broadcasts[] = ['show' => $show] + $day;
            }
        }

        usort($broadcasts, fn ($lhs, $rhs) => end($rhs['times']) <=> end($lhs['times']));

        return array_slice($broadcasts, 0, $limit);
    }

    /**
     * Yields the recorded hours of a show per broadcast day, newest day first and hours in order.
     *
     * @param array $rules Complete rows from Post::schedule().
     *
     * @return \Generator<int, array{date: Carbon, times: list<Carbon>}>
     */
    public static function days(array $rules): \Generator
    {
        if (!$rules || !get_field('radio_gemist_actief', 'option')) {
            return;
        }

        $hour = Carbon::now('Europe/Amsterdam')->startOfHour()->subHour();
        $end = $hour->copy()->subDays((int) get_field('radio_gemist_retentie', 'option'));

        while ($hour > $end) {
            $date = $hour->copy()->startOfDay();
            $dayname = BroadcastDay::WEEKDAY_NAMES[$date->dayOfWeekIso];
            $times = [];

            // Subtract an absolute hour so DST transitions cannot stall the loop.
            for (; $hour > $end && $hour >= $date; $hour = $hour->copy()->subUTCHour()) {
                $airs = fn ($rule) => in_array($dayname, $rule['fm_show_dagen'], true)
                    && $hour->copy()->setTimeFromTimeString($rule['fm_show_starttijd']) <= $hour
                    && $hour < RadioBroadcast::ruleEnd($hour, $rule['fm_show_eindtijd']);
                if (array_any($rules, $airs)) {
                    array_unshift($times, $hour);
                }
            }

            if ($times) {
                yield ['date' => $date, 'times' => $times];
            }
        }
    }
}
