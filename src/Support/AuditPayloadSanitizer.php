<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use MoonShine\MoonTrail\Enums\ActivityEvent;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;

final class AuditPayloadSanitizer
{
    /**
     * @param array<array-key,mixed> $data
     * @return array<string,array<string,mixed>>
     */
    public function properties(array $data, ?Model $subject = null): array
    {
        $policy = SensitiveDataPolicy::for($subject);
        $result = [];

        foreach (['old', 'attributes', 'changed'] as $key) {
            $value = $data[$key] ?? [];

            if ($value instanceof Collection) {
                $value = $value->all();
            }

            $result[$key] = is_array($value) ? $policy->sanitize($value) : [];
        }

        return $result;
    }

    /**
     * @return array<string,mixed>
     */
    public function snapshot(Model $model): array
    {
        return SensitiveDataPolicy::for($model, version: true)->sanitize($model->getAttributes());
    }

    /**
     * @param array<string,mixed> $data
     */
    public function logName(array $data): ?string
    {
        $log = array_key_exists('log_name', $data) ? $data['log_name'] : 'default';

        if ($log !== null && (! is_string($log) || $log === '' || mb_strlen($log) > 255)) {
            throw new PrivacyPolicyException;
        }

        return $log;
    }

    public function description(string $event): string
    {
        return ActivityEvent::tryFrom($event)->value ?? 'activity';
    }

    /**
     * @param array<string,array<string,mixed>> $properties
     * @return array<string,mixed>
     */
    public function eventEnvelope(array $properties, string $event, ?string $log): array
    {
        return $properties + ['description' => $this->description($event), 'log_name' => $log];
    }
}
