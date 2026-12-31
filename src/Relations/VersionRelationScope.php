<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;

/** Bounded, concrete identity-only verification for trusted version relations. */
final class VersionRelationScope
{
    public const MAX_EAGER_PARENTS = 40;

    public static function assertHydrated(Model $parent): void
    {
        $raw = $parent->getRawOriginal();
        $configured = config('moontrail.versioning.generation_attributes', []);
        $attribute = is_array($configured) ? ($configured[$parent::class] ?? null) : null;
        $anchor = is_string($attribute) ? $attribute : $parent->getCreatedAtColumn();

        if (! $parent->exists || ! array_key_exists($parent->getKeyName(), $raw)
            || VersionIdentity::canonicalKey($raw[$parent->getKeyName()]) !== VersionIdentity::modelKey($parent)
            || ($anchor !== null && ! array_key_exists($anchor, $raw)
                && ($attribute !== null || $parent->getConnection()->getSchemaBuilder()->hasColumn($parent->getTable(), $anchor)))) {
            throw new RuntimeException('Version relation requires a fully hydrated subject identity.');
        }
    }

    /** @return Builder<ModelVersion> */
    public static function empty(): Builder
    {
        return ModelVersion::query()->fromSub(ModelVersion::query()->whereRaw('1 = 0')->toBase(), 'model_versions')->useWritePdo();
    }

    /**
     * @param Builder<ModelVersion> $query
     * @return Builder<ModelVersion>
     */
    public static function direct(Builder $query, Model $parent, bool $latest): Builder
    {
        if (! $parent->exists) {
            return self::empty();
        }
        self::assertHydrated($parent);
        (new VersionStore)->scope($query, $parent);

        if ($latest) {
            $query->orderByDesc('version')->orderByDesc('id')->limit(1);
        }

        // All caller predicates (including an alternate boolean "or" form)
        // apply to a verified-only derived source, not the underlying table.
        return ModelVersion::query()->fromSub($query->toBase(), 'model_versions')
            ->useWritePdo()->orderByDesc('version')->orderByDesc('id');
    }

    /** @return array{string,string,string,string} */
    public static function proof(ModelVersion $version): array
    {
        $raw = $version->getRawOriginal();
        $fields = ['identity_digest', 'identity_generation', 'versionable_type', 'versionable_id'];
        $values = [];

        foreach ($fields as $field) {
            $value = $raw[$field] ?? null;

            if (! is_string($value) && ! is_int($value)) {
                throw new RuntimeException('Version relation proof is unavailable.');
            }
            $values[] = (string) $value;
        }

        /** @var array{string,string,string,string} $values */
        return $values;
    }

    /**
     * @param array<array-key,Model> $parents
     * @return array{Builder<ModelVersion>,array<int,array{string,string,string,string}>}
     */
    public static function eager(array $parents, bool $latest): array
    {
        if (count($parents) > self::MAX_EAGER_PARENTS) {
            throw new RuntimeException('Version relation eager load exceeds the verified parent batch limit.');
        }
        $query = ModelVersion::query();
        $proofs = [];
        $union = null;
        $seen = [];

        foreach ($parents as $parent) {
            self::assertHydrated($parent);
            $scope = (new VersionStore)->query($parent);
            // Identity-only proof, not an unrestricted payload query.
            $row = (clone $scope)->first(['identity_digest', 'identity_generation', 'versionable_type', 'versionable_id']);

            if (! $row instanceof ModelVersion) {
                continue;
            }
            $proof = self::proof($row);
            $proofs[spl_object_id($parent)] = $proof;
            $key = serialize($proof);

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($latest) {
                $scope->orderByDesc('version')->orderByDesc('id')->limit(1);
            }
            $part = $query->getModel()->getConnection()->query()->fromSub($scope->toBase(), 'moontrail_verified_versions');

            $union = $union === null ? $part : $union->unionAll($part);
        }

        if ($union === null) {
            return [self::empty(), $proofs];
        }

        return [$query->fromSub($union, 'model_versions')->useWritePdo()->orderByDesc('version')->orderByDesc('id'), $proofs];
    }
}
