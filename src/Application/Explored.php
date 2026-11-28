<?php

declare(strict_types=1);

namespace JeroenG\Explorer\Application;

interface Explored
{
    /** @return mixed */
    public function getScoutKey();

    /** @return string */
    public function searchableAs();

    /** @return array */
    public function toSearchableArray();

    public function mappableAs(): array;
}
