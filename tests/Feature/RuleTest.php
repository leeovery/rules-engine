<?php

declare(strict_types=1);

use LeeOvery\RulesEngine\Condition;
use LeeOvery\RulesEngine\Models\Rule;

describe('hashCondition', function (): void {
    it('returns a 64 character sha256 hash', function (): void {
        $hash = Rule::hashCondition(Condition::where('field', 'value'));

        expect(strlen($hash))->toBe(64);
    });

    it('produces same hash for equivalent conditions', function (): void {
        $condition1 = Condition::where('field', 'value');
        $condition2 = Condition::where('field', 'value');

        expect(Rule::hashCondition($condition1))->toBe(Rule::hashCondition($condition2));
    });

    it('produces different hash for different conditions', function (): void {
        $condition1 = Condition::where('field', 'value1');
        $condition2 = Condition::where('field', 'value2');

        expect(Rule::hashCondition($condition1))->not->toBe(Rule::hashCondition($condition2));
    });

    it('hashes a condition without unscored groups as it always has, so stored rules keep their hashes', function (): void {
        $condition = Condition::where('merchant', 'TESCO')->where(fn ($q) => $q->where('amount', '>', 100));

        expect(Rule::hashCondition($condition))->toBe(hash('sha256', '[{"type":"basic","boolean":"and","field":"merchant","operator":"=","value":"TESCO"},{"type":"nested","boolean":"and","clauses":[{"type":"basic","boolean":"and","field":"amount","operator":">","value":100}]}]'));
    });

    it('tells an unscored group from a scored one', function (): void {
        expect(Rule::hashCondition(Condition::where('merchant', 'TESCO')->unscored(fn ($q) => $q->where('cardholder', 'alex'))))
            ->not->toBe(Rule::hashCondition(Condition::where('merchant', 'TESCO')->where(fn ($q) => $q->where('cardholder', 'alex'))));
    });
});
