<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LeeOvery\RulesEngine\Condition;
use LeeOvery\RulesEngine\ConditionBuilder;
use LeeOvery\RulesEngine\Events\RuleSetVersionPublished;
use LeeOvery\RulesEngine\Exceptions\CannotPublishRuleSetException;
use LeeOvery\RulesEngine\Facades\RulesEngine;
use LeeOvery\RulesEngine\Models\Rule;
use LeeOvery\RulesEngine\Models\RuleSetVersion;
use LeeOvery\RulesEngine\PendingRuleSet;
use LeeOvery\RulesEngine\RuleDefinition;
use LeeOvery\RulesEngine\RuleReference;
use LeeOvery\RulesEngine\Tests\Fixtures\Category;
use LeeOvery\RulesEngine\Tests\Fixtures\Merchant;
use LeeOvery\RulesEngine\Tests\Fixtures\TestRuleSet;

function merchantRules(): PendingRuleSet
{
    return RulesEngine::ruleSet(TestRuleSet::MerchantCategories);
}

/** @return array<int, mixed> */
function restoredKeysOf(RuleSetVersion $version): array
{
    return $version->rules->pluck('key')->all();
}

/** @return array{string, string, mixed, mixed, mixed} */
function storedFormOf(Rule $rule): array
{
    return [
        $rule->uuid,
        $rule->key,
        $rule->getRawOriginal('condition'),
        $rule->getAttributes()['condition_hash'],
        [$rule->value, $rule->metadata],
    ];
}

beforeEach(function (): void {
    $this->first = merchantRules()
        ->rule('tesco', Condition::where('merchant', 'TESCO'), Category::Groceries)
        ->rule(
            'shell',
            Condition::whereStartsWith('merchant', 'SHELL')->where(fn (ConditionBuilder $condition) => $condition->where('country', 'GB')->orWhere('country', 'IE')),
            Category::Fuel,
            ['owner' => 'lee', 'tags' => ['car', 'weekly']],
        )
        ->rule('pret', Condition::where('merchant', 'PRET'), Category::EatingOut)
        ->rule('fallback', Condition::always(), Category::Uncategorised)
        ->publish();

    $this->uuids = $this->first->rules->pluck('uuid', 'key')->all();
    $this->shell = $this->first->rules->sole('key', 'shell');

    merchantRules()->removeRule('shell')->publish();
});

it('puts a removed rule back, last, under its own uuid and exactly as it was stored', function (): void {
    $version = merchantRules()->restoreRule($this->uuids['shell'])->publish();

    expect($version->version)->toBe(3)
        ->and(restoredKeysOf($version))->toBe(['tesco', 'pret', 'fallback', 'shell'])
        ->and(storedFormOf($version->rules->sole('key', 'shell')->refresh()))->toBe(storedFormOf($this->shell))
        ->and($version->rules->pluck('uuid', 'key')->sortKeys()->all())->toBe(collect($this->uuids)->sortKeys()->all());
});

it('puts a removed rule back before or after another', function (array $place, array $keys): void {
    $version = merchantRules()->restoreRule($this->uuids['shell'], ...$place)->publish();

    expect(restoredKeysOf($version))->toBe($keys)
        ->and($version->rules->sole('key', 'shell')->uuid)->toBe($this->uuids['shell']);
})->with([
    'before' => [['before' => 'pret'], ['tesco', 'shell', 'pret', 'fallback']],
    'before, by enum' => [['before' => Merchant::Tesco], ['shell', 'tesco', 'pret', 'fallback']],
    'after' => [['after' => 'tesco'], ['tesco', 'shell', 'pret', 'fallback']],
]);

it('shows a restored rule as added in the preview, the changes and the event', function (): void {
    Event::fake([RuleSetVersionPublished::class]);
    $added = [new RuleReference($this->uuids['shell'], 'shell')];

    $preview = merchantRules()->restoreRule($this->uuids['shell'], after: 'tesco')->preview();

    expect($preview->changes->added)->toEqual($added)
        ->and($preview->changes->moved)->toBe([])
        ->and($preview->changes->removed)->toBe([])
        ->and(array_map(fn (RuleDefinition $rule): ?string => $rule->uuid, $preview->rules))
        ->toBe([$this->uuids['tesco'], $this->uuids['shell'], $this->uuids['pret'], $this->uuids['fallback']])
        ->and(RuleSetVersion::query()->count())->toBe(2);

    merchantRules()->restoreRule($this->uuids['shell'], after: 'tesco')->publish();

    expect(RulesEngine::changes(TestRuleSet::MerchantCategories, from: 2, to: 3)->added)->toEqual($added);
    Event::assertDispatched(RuleSetVersionPublished::class, function (RuleSetVersionPublished $event) use ($added): bool {
        expect($event->changes->added)->toEqual($added)
            ->and($event->changes->removed)->toBe([])
            ->and($event->changes->moved)->toBe([]);

        return true;
    });
});

it('matches the restored rule by its own uuid when resolving', function (): void {
    merchantRules()->restoreRule($this->uuids['shell'])->publish();

    $match = RulesEngine::for(TestRuleSet::MerchantCategories)
        ->with(['merchant' => 'SHELL GARAGE', 'country' => 'GB'])
        ->first();

    expect($match?->uuid)->toBe($this->uuids['shell'])
        ->and($match?->key)->toBe('shell')
        ->and($match?->version)->toBe(3);
});

it('restores the rule as the latest version that held it left it', function (): void {
    merchantRules()->restoreRule($this->uuids['shell'])->publish();
    merchantRules()->updateRule('shell', value: Category::EatingOut, metadata: ['owner' => 'sam'])->renameRule('shell', 'shell-garages')->publish();
    merchantRules()->removeRule('shell-garages')->publish();

    $restored = merchantRules()->restoreRule($this->uuids['shell'])->publish()->rules->sole('uuid', $this->uuids['shell']);

    expect($restored->key)->toBe('shell-garages')
        ->and($restored->value)->toBe('eating-out')
        ->and($restored->metadata)->toBe(['owner' => 'sam']);
});

it('restores alongside other edits in one publish, applied in order', function (): void {
    $version = merchantRules()
        ->addRule('aldi', Condition::where('merchant', 'ALDI'), Category::Groceries)
        ->restoreRule($this->uuids['shell'], before: 'aldi')
        ->renameRule('shell', 'shell-garages')
        ->updateRule('shell-garages', value: Category::EatingOut)
        ->moveRule('pret', after: 'aldi')
        ->removeRule('tesco')
        ->publish();

    $changes = RulesEngine::changes(TestRuleSet::MerchantCategories, from: 2, to: 3);

    expect($version->rules->pluck('value', 'key')->all())->toBe([
        'fallback' => 'uncategorised',
        'shell-garages' => 'eating-out',
        'aldi' => 'groceries',
        'pret' => 'eating-out',
    ])
        ->and($version->rules->sole('key', 'shell-garages')->uuid)->toBe($this->uuids['shell'])
        ->and(array_map(fn (RuleReference $rule): string => $rule->key, $changes->added))->toBe(['shell-garages', 'aldi'])
        ->and($changes->renamed)->toBe([])
        ->and($changes->valueChanged)->toBe([]);
});

it('finds a uuid given in capitals', function (): void {
    $version = merchantRules()->restoreRule(strtoupper($this->uuids['shell']))->publish();

    expect($version->rules->sole('key', 'shell')->uuid)->toBe($this->uuids['shell']);
});

it('restores once an earlier edit in the publish frees its key', function (): void {
    merchantRules()->addRule('shell', Condition::where('merchant', 'SHELL'), Category::Fuel)->publish();

    $version = merchantRules()->renameRule('shell', 'shell-new-site')->restoreRule($this->uuids['shell'], before: 'shell-new-site')->publish();

    expect(restoredKeysOf($version))->toBe(['tesco', 'pret', 'fallback', 'shell', 'shell-new-site'])
        ->and($version->rules->sole('key', 'shell')->uuid)->toBe($this->uuids['shell']);
});

it('reads the set\'s history when it publishes, not when the restore is asked for', function (): void {
    $restore = merchantRules()->restoreRule($this->uuids['pret']);

    merchantRules()->removeRule('pret')->publish();

    expect($restore->publish()->rules->sole('key', 'pret')->uuid)->toBe($this->uuids['pret']);
});

describe('refusals', function (): void {
    it('refuses a uuid no version of the set ever held', function (string $uuid): void {
        expect(fn () => merchantRules()->restoreRule($uuid)->publish())->toThrow(
            CannotPublishRuleSetException::class,
            "No version of rule set 'merchant-categories' has held a rule with uuid '{$uuid}', so it can't be restored.",
        );
    })->with([
        'an unknown uuid' => [(string) Str::uuid7()],
        'not a uuid' => ['shell'],
    ]);

    it('refuses a uuid held only by another rule set', function (): void {
        $other = RulesEngine::ruleSet('templates')->rule('default', Condition::always(), 'template_default')->publish();
        RulesEngine::ruleSet('templates')->rule('a', Condition::where('category', 'A'), 'template_a')->publish();
        $uuid = $other->rules->sole()->uuid;

        expect(fn () => merchantRules()->restoreRule($uuid)->publish())->toThrow(
            CannotPublishRuleSetException::class,
            "No version of rule set 'merchant-categories' has held a rule with uuid '{$uuid}', so it can't be restored.",
        );
    });

    it('refuses a rule set that does not exist', function (): void {
        $uuid = (string) Str::uuid7();

        RulesEngine::ruleSet('templates')->restoreRule($uuid)->publish();
    })->throws(CannotPublishRuleSetException::class, "No version of rule set 'templates' has held a rule with uuid");

    it('refuses a rule that is in the set now, under any key', function (): void {
        merchantRules()->renameRule('tesco', 'tesco-stores')->publish();

        merchantRules()->restoreRule($this->uuids['tesco'])->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' already holds the rule with uuid '");

    it('refuses to restore one rule twice in a publish', function (): void {
        merchantRules()->restoreRule($this->uuids['shell'])->restoreRule($this->uuids['shell'])->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' already holds the rule with uuid '");

    it('refuses a key that is in the set now', function (): void {
        merchantRules()->addRule('shell', Condition::where('merchant', 'SHELL'), Category::Fuel)->publish();

        merchantRules()->restoreRule($this->uuids['shell'])->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' already has a rule 'shell'.");

    it('refuses a condition that is in the set now', function (): void {
        merchantRules()->addRule('shell-garages', $this->shell->condition, Category::Fuel)->publish();

        merchantRules()->restoreRule($this->uuids['shell'])->publish();
    })->throws(CannotPublishRuleSetException::class, "Rules 'shell-garages' and 'shell' in rule set 'merchant-categories' have the same condition.");

    it('refuses a place next to a rule that is not there', function (): void {
        merchantRules()->restoreRule($this->uuids['shell'], after: 'lidl')->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'merchant-categories' has no rule 'lidl'.");

    it('refuses both before and after, straight away', function (): void {
        expect(fn () => merchantRules()->restoreRule($this->uuids['shell'], before: 'pret', after: 'tesco'))->toThrow(
            CannotPublishRuleSetException::class,
            "The rule with uuid '{$this->uuids['shell']}' in rule set 'merchant-categories' can be restored before a rule or after one, not both.",
        );
    });

    it('publishes nothing when a restore is refused', function (): void {
        expect(fn () => merchantRules()->updateRule('tesco', value: Category::Fuel)->restoreRule((string) Str::uuid7())->publish())
            ->toThrow(CannotPublishRuleSetException::class);

        expect(RulesEngine::versions(TestRuleSet::MerchantCategories))->toHaveCount(2);
    });
});

describe('complete lists', function (): void {
    it('refuses a restore mixed with a list, either way round', function (Closure $mix): void {
        $mix(merchantRules());
    })->with([
        'list then restore' => [fn (PendingRuleSet $pending) => $pending->rule('a', Condition::always(), 'a')->restoreRule('x')],
        'restore then list' => [fn (PendingRuleSet $pending) => $pending->restoreRule('x')->rule('a', Condition::always(), 'a')],
    ])->throws(CannotPublishRuleSetException::class, "Publish rule set 'merchant-categories' either as a complete list of rules or as edits, not both.");

    it('keeps a restored rule\'s uuid by key in the next list, and still gives a key that comes back in a list a new uuid', function (): void {
        merchantRules()->restoreRule($this->uuids['shell'])->removeRule('pret')->publish();

        $version = merchantRules()
            ->rule('shell', Condition::where('merchant', 'SHELL'), Category::Fuel)
            ->rule('pret', Condition::where('merchant', 'PRET'), Category::EatingOut)
            ->rule('fallback', Condition::always(), Category::Uncategorised)
            ->publish();

        expect($version->rules->sole('key', 'shell')->uuid)->toBe($this->uuids['shell'])
            ->and($version->rules->sole('key', 'fallback')->uuid)->toBe($this->uuids['fallback'])
            ->and($version->rules->sole('key', 'pret')->uuid)->not->toBe($this->uuids['pret']);
    });
});

describe('dated sets', function (): void {
    beforeEach(function (): void {
        $this->tea = RulesEngine::ruleSet(TestRuleSet::DividendRates)
            ->effectiveFrom('2026-01-01')
            ->rule('tea', Condition::where('drink', 'tea'), 100)
            ->rule('coffee', Condition::where('drink', 'coffee'), 150)
            ->publish()
            ->rules->sole('key', 'tea')->uuid;

        $this->biscuits = RulesEngine::ruleSet(TestRuleSet::DividendRates)
            ->effectiveFrom('2026-07-01')
            ->updateRule('tea', value: 200)
            ->addRule('biscuits', Condition::where('drink', 'biscuits'), 50)
            ->publish()
            ->rules->sole('key', 'biscuits')->uuid;

        RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->removeRule('tea')->publish();
    });

    it('restores the rule as the versions in force on the restore\'s date left it, not as the newest left it', function (): void {
        $version = RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->restoreRule($this->tea)->publish();

        expect($version->rules->pluck('value', 'key')->all())->toBe(['coffee' => 150, 'tea' => 100])
            ->and(RulesEngine::for(TestRuleSet::DividendRates)->asOf('2026-04-01')->with('drink', 'tea')->first()?->uuid)->toBe($this->tea);
    });

    it('refuses a rule that no version in force on or before the restore\'s date held', function (): void {
        expect(fn () => RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->restoreRule($this->biscuits)->publish())->toThrow(
            CannotPublishRuleSetException::class,
            "No version of rule set 'uk.dividend-rates' in force on or before 2026-03-01 has held a rule with uuid '{$this->biscuits}', so it can't be restored then.",
        );
    });

    it('refuses a uuid the set never held, or a string that is not a uuid, as never held', function (string $uuid): void {
        expect(fn () => RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->restoreRule($uuid)->publish())->toThrow(
            CannotPublishRuleSetException::class,
            "No version of rule set 'uk.dividend-rates' has held a rule with uuid '{$uuid}', so it can't be restored.",
        );
    })->with([
        'an unknown uuid' => [(string) Str::uuid7()],
        'not a uuid' => ['tea'],
    ]);

    it('takes the higher-numbered of two versions on the same date', function (): void {
        RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-01-01')->updateRule('tea', value: 120)->publish();

        $version = RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->restoreRule($this->tea)->publish();

        expect($version->rules->sole('key', 'tea')->value)->toBe(120);
    });

    it('takes a correction published later for an earlier date than the removal', function (): void {
        RulesEngine::ruleSet(TestRuleSet::DividendRates)
            ->effectiveFrom('2026-02-01')
            ->updateRule('tea', value: 110, metadata: ['corrected' => true])
            ->publish();

        $tea = RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->restoreRule($this->tea)->publish()->rules->sole('key', 'tea');

        expect($tea->value)->toBe(110)
            ->and($tea->metadata)->toBe(['corrected' => true]);
    });

    it('previews a dated restore as an addition to the version in force on its date', function (): void {
        $preview = RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-03-01')->restoreRule($this->tea, before: 'coffee')->preview();

        expect($preview->previousVersion)->toBe(3)
            ->and(array_map(fn (RuleDefinition $rule): array => [$rule->key, $rule->value], $preview->rules))->toBe([['tea', 100], ['coffee', 150]])
            ->and($preview->changes->added)->toEqual([new RuleReference($this->tea, 'tea')])
            ->and(RulesEngine::versions(TestRuleSet::DividendRates))->toHaveCount(3);
    });

    it('refuses a rule the version in force on its date still holds', function (): void {
        RulesEngine::ruleSet(TestRuleSet::DividendRates)->effectiveFrom('2026-02-01')->restoreRule($this->tea)->publish();
    })->throws(CannotPublishRuleSetException::class, "Rule set 'uk.dividend-rates' already holds the rule with uuid '");
});
