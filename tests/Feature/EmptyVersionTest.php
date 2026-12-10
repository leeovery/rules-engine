<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LeeOvery\RulesEngine\Condition;
use LeeOvery\RulesEngine\Events\RuleSetVersionPublished;
use LeeOvery\RulesEngine\Exceptions\CannotPublishRuleSetException;
use LeeOvery\RulesEngine\Exceptions\NoMatchingRuleException;
use LeeOvery\RulesEngine\Facades\RulesEngine;
use LeeOvery\RulesEngine\Models\RuleSetVersion;
use LeeOvery\RulesEngine\PendingRule;
use LeeOvery\RulesEngine\PendingRuleSet;
use LeeOvery\RulesEngine\RuleReference;
use LeeOvery\RulesEngine\Tests\Fixtures\Category;
use LeeOvery\RulesEngine\Tests\Fixtures\TestRuleSet;

function merchantCategories(): PendingRuleSet
{
    return RulesEngine::ruleSet(TestRuleSet::MerchantCategories);
}

function emptyMerchantCategories(): RuleSetVersion
{
    return merchantCategories()->removeRule('tesco')->removeRule('shell')->allowEmpty()->publish();
}

function lookUpTesco(): PendingRule
{
    return RulesEngine::for(TestRuleSet::MerchantCategories)->with('merchant', 'TESCO');
}

/**
 * @param  list<RuleReference>  $references
 * @return list<string>
 */
function ruleKeysIn(array $references): array
{
    return array_map(fn (RuleReference $reference): string => $reference->key, $references);
}

beforeEach(function (): void {
    $this->first = merchantCategories()
        ->rule('tesco', Condition::where('merchant', 'TESCO'), Category::Groceries)
        ->rule('shell', Condition::where('merchant', 'SHELL'), Category::Fuel)
        ->publish();
});

describe('without allowEmpty()', function (): void {
    it('refuses a builder with nothing in it, as before', function (): void {
        expect(fn () => merchantCategories()->publish())
            ->toThrow(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' can't be published without rules.")
            ->and(RulesEngine::versions(TestRuleSet::MerchantCategories))->toHaveCount(1);
    });

    it('refuses edits that remove every rule', function (): void {
        expect(fn () => merchantCategories()->removeRule('tesco')->removeRule('shell')->publish())
            ->toThrow(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' can't be published without rules.")
            ->and(RulesEngine::versions(TestRuleSet::MerchantCategories))->toHaveCount(1);
    });

    it('refuses to preview a set left with no rules', function (): void {
        merchantCategories()->removeRule('tesco')->removeRule('shell')->preview();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' can't be published without rules.");

    it('refuses to revert to a version with no rules', function (): void {
        emptyMerchantCategories();

        merchantCategories()->revertTo(2);
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' can't be published without rules.");

    it('refuses with allowEmpty(false)', function (): void {
        merchantCategories()->removeRule('tesco')->removeRule('shell')->allowEmpty(false)->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' can't be published without rules.");
});

describe('with allowEmpty()', function (): void {
    it('publishes edits that remove every rule', function (): void {
        $version = emptyMerchantCategories();

        expect($version->version)->toBe(2)
            ->and($version->rules)->toBeEmpty()
            ->and(RulesEngine::version(TestRuleSet::MerchantCategories, 2)->rules)->toBeEmpty();
    });

    it('refuses a builder with nothing in it onto a set with rules', function (array $removals): void {
        $pending = merchantCategories()->allowEmpty();

        foreach ($removals as $key) {
            $pending->removeRule($key);
        }

        expect(fn () => $pending->publish())
            ->toThrow(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' was given no rules, edits or revert to publish.")
            ->and(fn () => $pending->preview())
            ->toThrow(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' was given no rules, edits or revert to publish.")
            ->and(RulesEngine::versions(TestRuleSet::MerchantCategories))->toHaveCount(1);
    })->with(['no removals' => [[]]]);

    it('still publishes rules', function (): void {
        $version = merchantCategories()->removeRule('shell')->allowEmpty()->publish();

        expect($version->rules->pluck('key')->all())->toBe(['tesco']);
    });

    it('creates a rule set with no rules', function (): void {
        $version = RulesEngine::ruleSet('templates')->allowEmpty()->publish();

        expect($version->version)->toBe(1)
            ->and($version->rules)->toBeEmpty()
            ->and(RulesEngine::for('templates')->first())->toBeNull();
    });

    it('previews a set left with no rules', function (): void {
        $preview = merchantCategories()->removeRule('tesco')->removeRule('shell')->allowEmpty()->preview();

        expect($preview->version)->toBe(2)
            ->and($preview->previousVersion)->toBe(1)
            ->and($preview->rules)->toBe([])
            ->and(ruleKeysIn($preview->changes->removed))->toBe(['tesco', 'shell'])
            ->and(RulesEngine::versions(TestRuleSet::MerchantCategories))->toHaveCount(1);
    });

    it('reverts to a version with no rules', function (): void {
        emptyMerchantCategories();
        publishUndated(TestRuleSet::MerchantCategories, Category::Uncategorised);

        $version = merchantCategories()->allowEmpty()->revertTo(2);

        expect($version->version)->toBe(4)
            ->and($version->rules)->toBeEmpty();
    });

    it('announces every rule as removed', function (): void {
        Event::fake([RuleSetVersionPublished::class]);

        emptyMerchantCategories();

        Event::assertDispatched(fn (RuleSetVersionPublished $event): bool => $event->version === 2
            && ruleKeysIn($event->changes->removed) === ['tesco', 'shell']
            && $event->changes->added === []);
    });

    it('compares a version with no rules with its neighbours', function (): void {
        emptyMerchantCategories();
        publishUndated(TestRuleSet::MerchantCategories, Category::Uncategorised);

        expect(ruleKeysIn(RulesEngine::changes(TestRuleSet::MerchantCategories, from: 1, to: 2)->removed))->toBe(['tesco', 'shell'])
            ->and(ruleKeysIn(RulesEngine::changes(TestRuleSet::MerchantCategories, from: 2, to: 3)->added))->toBe(['value'])
            ->and(RulesEngine::changes(TestRuleSet::MerchantCategories, from: 2, to: 2)->isEmpty())->toBeTrue();
    });
});

describe('resolving against a version with no rules', function (): void {
    beforeEach(function (): void {
        emptyMerchantCategories();
    });

    it('matches nothing', function (): void {
        expect(lookUpTesco()->resolve())->toBeEmpty()
            ->and(lookUpTesco()->all())->toBe([])
            ->and(lookUpTesco()->first())->toBeNull()
            ->and(lookUpTesco()->firstValue())->toBeNull();
    });

    it('throws from sole() as when nothing matches', function (): void {
        lookUpTesco()->sole();
    })->throws(NoMatchingRuleException::class, "No matching rule found in RuleSet 'merchant-categories'.");

    it('throws from soleValue() as when nothing matches', function (): void {
        lookUpTesco()->soleValue();
    })->throws(NoMatchingRuleException::class, "No matching rule found in RuleSet 'merchant-categories'.");

    it('matches nothing from the cache', function (): void {
        $ruleQueriesFor = function (Closure $resolve): int {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $resolve();

            return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "rules"'))->count();
        };

        $first = null;
        $second = null;

        expect($ruleQueriesFor(function () use (&$first): void {
            $first = lookUpTesco()->cache(60)->first();
        }))->toBe(1)
            ->and($ruleQueriesFor(function () use (&$second): void {
                $second = lookUpTesco()->cache(60)->first();
            }))->toBe(0)
            ->and($first)->toBeNull()
            ->and($second)->toBeNull();
    });

    it('stops cached matches from the version before it', function (): void {
        expect(lookUpTesco()->atVersion(1)->cache(60)->firstValue())->toBe('groceries')
            ->and(lookUpTesco()->cache(60)->firstValue())->toBeNull();
    });

    it('still finds the older rules at their version', function (): void {
        expect(lookUpTesco()->atVersion(1)->firstValue())->toBe('groceries');
    });

    it('refuses an edit to a rule it no longer has', function (): void {
        merchantCategories()->updateRule('tesco', value: Category::EatingOut)->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' has no rule 'tesco'.");

    it('matches again once rules are published onto it', function (): void {
        $version = merchantCategories()
            ->addRule('tesco', Condition::where('merchant', 'TESCO'), Category::EatingOut)
            ->publish();

        expect($version->version)->toBe(3)
            ->and($version->rules->firstOrFail()->uuid)->not->toBe($this->first->rules->firstOrFail()->uuid)
            ->and(lookUpTesco()->firstValue())->toBe('eating-out');
    });

    it('matches again once a list is published onto it', function (): void {
        publishUndated(TestRuleSet::MerchantCategories, Category::Uncategorised);

        expect(lookUpTesco()->firstValue())->toBe('uncategorised');
    });
});

describe('a dated version with no rules', function (): void {
    beforeEach(function (): void {
        publishDated(TestRuleSet::DividendRates, '2025-04-06', ['ordinary' => '0.0875']);

        RulesEngine::ruleSet(TestRuleSet::DividendRates)
            ->effectiveFrom('2026-04-06')
            ->removeRule('value')
            ->allowEmpty()
            ->publish();
    });

    it('is in force from its date, with no fallback to the version before it', function (): void {
        expect(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2026-04-06')->first())->toBeNull()
            ->and(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2027-01-01')->first())->toBeNull();
    });

    it('leaves the version before it in force before its date', function (): void {
        expect(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2026-04-05')->firstValue())->toBe(['ordinary' => '0.0875']);
    });

    it('leaves the version before it pinned by number', function (): void {
        expect(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2026-05-01')->atVersion(1)->firstValue())
            ->toBe(['ordinary' => '0.0875']);
    });

    it('is followed by a version with rules', function (): void {
        $version = RulesEngine::ruleSet(TestRuleSet::DividendRates)
            ->effectiveFrom('2027-04-06')
            ->rule('rates', Condition::always(), ['ordinary' => '0.1075'])
            ->publish();

        expect($version->version)->toBe(3)
            ->and(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2027-04-06')->firstValue())->toBe(['ordinary' => '0.1075'])
            ->and(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2026-04-06')->first())->toBeNull();
    });
});

it('still finds the older rules as known before it was published', function (): void {
    $this->travel(1)->minute();
    $knownBefore = now();
    $this->travel(1)->minute();

    emptyMerchantCategories();

    expect(lookUpTesco()->first())->toBeNull()
        ->and(lookUpTesco()->knownAt($knownBefore)->firstValue())->toBe('groceries');
});

it('counts a version with no rules as the newest', function (): void {
    emptyMerchantCategories();

    expect(RulesEngine::newestVersion(TestRuleSet::MerchantCategories)->version)->toBe(2);
});
