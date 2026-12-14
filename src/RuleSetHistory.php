<?php

declare(strict_types=1);

namespace LeeOvery\RulesEngine;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LeeOvery\RulesEngine\Exceptions\CannotPublishRuleSetException;
use LeeOvery\RulesEngine\Models\RuleSet;
use LeeOvery\RulesEngine\Models\RuleSetVersion;

/**
 * @internal
 */
final readonly class RuleSetHistory
{
    public function __construct(
        private string $name,
        private ?RuleSet $ruleSet,
        private ?CarbonImmutable $effectiveFrom,
    ) {}

    public function lastHeld(string $uuid): RuleDefinition
    {
        $version = $this->versionsHolding($uuid)?->followedOn($this->effectiveFrom)->first()
            ?? throw $this->cannotRestore($uuid);

        return RuleDefinition::fromRule($version->rules()->where('uuid', $uuid)->sole());
    }

    private function cannotRestore(string $uuid): CannotPublishRuleSetException
    {
        return $this->effectiveFrom !== null && $this->versionsHolding($uuid)?->exists() === true
            ? CannotPublishRuleSetException::notHeldBy($this->name, $uuid, $this->effectiveFrom->toDateString())
            : CannotPublishRuleSetException::neverHeldRule($this->name, $uuid);
    }

    /**
     * @return HasMany<RuleSetVersion, RuleSet>|null
     */
    private function versionsHolding(string $uuid): ?HasMany
    {
        return Str::isUuid($uuid) ? $this->ruleSet?->versions()->holdingRule($uuid) : null;
    }
}
