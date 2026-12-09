<?php

namespace App\Models\Concerns;

use DateTimeInterface;

/**
 * Store every date attribute as UTC, whatever zone the value arrives in.
 *
 * Eloquent formats a date as it is, without converting it: a Carbon in
 * Europe/Copenhagen saying 10:00 is written as "10:00" and read back as
 * 10:00 UTC — an hour off, silently. The columns are plain `timestamp`s
 * holding UTC by convention, so this makes the convention hold on write.
 *
 * It covers attributes only. A date bound into a query (`where('starts_at',
 * '<', $time)`) is formatted the same raw way, so code that compares dates
 * in SQL still converts its own values to UTC first.
 */
trait StoresDatesInUtc
{
    /**
     * @param  mixed  $value
     * @return mixed
     */
    public function fromDateTime($value)
    {
        if ($value instanceof DateTimeInterface) {
            $value = $this->asDateTime($value)->copy()->utc();
        }

        return parent::fromDateTime($value);
    }
}
