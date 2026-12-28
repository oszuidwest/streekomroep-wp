<?php

namespace Streekomroep;

use Carbon\Carbon;
use Timber\Timber;

class Post extends \Timber\Post
{
    public $_region;
    public $_topic;
    public $_schedule;

    public function region()
    {
        if ($this->_region === null) {
            $id = yoast_get_primary_term_id('regio', $this->ID);
            $this->_region = $id ? Timber::get_term($id) : ($this->terms('regio')[0] ?? false);
        }
        return $this->_region;
    }

    /**
     * Retrieves complete FM schedule rows for this show.
     *
     * @return array Complete rows, or an empty array for other post types.
     */
    public function schedule(): array
    {
        return $this->_schedule ??= \zw_fm_schedule_rows($this->meta('fm_show_programmatie'));
    }

    /** @return \Generator<int, RadioBroadcast> */
    public function broadcastsOn(Carbon $date): \Generator
    {
        $dayname = BroadcastDay::WEEKDAY_NAMES[$date->dayOfWeekIso];
        foreach ($this->schedule() as $rule) {
            if (in_array($dayname, $rule['fm_show_dagen'], true)) {
                $start = $date->copy()->setTimeFromTimeString($rule['fm_show_starttijd']);
                // The time field has no 24:00, so an end of 00:00:00 means the next midnight.
                $end = $date->copy()->setTimeFromTimeString($rule['fm_show_eindtijd'] === '00:00:00' ? '24:00:00' : $rule['fm_show_eindtijd']);
                yield new RadioBroadcast($this, $start, $end);
            }
        }
    }

    /**
     * Yields the hours the audio logger should have of this show per day, newest day first and hours in order.
     *
     * @return \Generator<int, array{date: Carbon, times: list<Carbon>}>
     */
    public function recordings(): \Generator
    {
        if (!$this->schedule() || !get_field('radio_gemist_actief', 'option')) {
            return;
        }

        $retention = (int) get_field('radio_gemist_retentie', 'option');
        $last = Carbon::now('Europe/Amsterdam')->startOfHour()->subHour();
        $end = $last->copy()->subDays($retention);

        foreach (range(0, $retention) as $age) {
            $date = $last->copy()->startOfDay()->subDays($age);
            $times = [];
            foreach ($this->broadcastsOn($date) as $broadcast) {
                // Add an absolute hour, so the hour that repeats in autumn counts twice.
                for ($hour = $broadcast->start->ceilHour(); $hour < $broadcast->end; $hour = $hour->copy()->addUTCHour()) {
                    if ($hour > $end && $hour <= $last) {
                        $times[$hour->timestamp] = $hour;
                    }
                }
            }

            if ($times) {
                ksort($times);
                yield ['date' => $date, 'times' => array_values($times)];
            }
        }
    }

    public function topic()
    {
        return $this->_topic ??= ($this->terms('dossier')[0] ?? null);
    }
}
