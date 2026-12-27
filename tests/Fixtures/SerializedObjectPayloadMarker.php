<?php

namespace App\Tests\Fixtures;

final class SerializedObjectPayloadMarker
{
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A legacy serialized cache object must never be instantiated.');
    }
}
