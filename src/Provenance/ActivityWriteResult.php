<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Provenance;

use RuntimeException;

/** Internal audit result; a bare activity ID never asserts provenance. */
final readonly class ActivityWriteResult
{
    /** @param array<string,mixed> $evidence */
    private function __construct(public ActivityWriteStatus $status, public ?int $activityId, public array $evidence) {}

    public static function unverified(ActivityWriteStatus $status, ?int $activityId = null): self
    {
        if ($status === ActivityWriteStatus::Recorded) {
            throw new RuntimeException('Recorded activity requires evidence.');
        }

        return new self($status, $activityId, []);
    }

    /** @param array<string,mixed> $evidence */
    public static function recorded(int $id, array $evidence): self
    {
        return new self(ActivityWriteStatus::Recorded, $id, $evidence);
    }

    /** @return array<string,mixed> */
    public function metadata(): array
    {
        return ['status' => $this->status->value] + $this->evidence;
    }
}
