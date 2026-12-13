<?php

namespace Streekomroep;

use Timber\Timber;

class Post extends \Timber\Post
{
    public $_region;
    public $_topic;
    public $_schedule;

    public function region()
    {
        return $this->resolveRegion();
    }

    protected function resolveRegion()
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

    public function topic()
    {
        if (!$this->_topic) {
            $this->_topic = $this->terms('dossier')[0] ?? null;
        }
        return $this->_topic;
    }
}
