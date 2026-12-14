<?php

declare(strict_types=1);

namespace LeeOvery\RulesEngine;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LeeOvery\RulesEngine\Exceptions\CannotPublishRuleSetException;
use LeeOvery\RulesEngine\Models\RuleSet;

final readonly class RuleSetHistory
{
    public function __construct(
        private string $name,
        private ?RuleSet $ruleSet = null,
        private ?CarbonImmutable $effectiveFrom = null,
    ) {}

    public function lastHeld(string $uuid): RuleDefinition
    {
        $version = Str::isUuid($uuid)
            ? $this->ruleSet?->versions()->holdingRule($uuid)->followedOn($this->effectiveFrom)->first()
            : null;

        throw_if($version === null, $this->neverHeld($uuid));

        return RuleDefinition::fromRule($version->rules()->where('uuid', $uuid)->sole());
    }

    private function neverHeld(string $uuid): CannotPublishRuleSetException
    {
        return $this->effectiveFrom === null
            ? CannotPublishRuleSetException::neverHeldRule($this->name, $uuid)
            : CannotPublishRuleSetException::notHeldBy($this->name, $uuid, $this->effectiveFrom->toDateString());
    }
}
