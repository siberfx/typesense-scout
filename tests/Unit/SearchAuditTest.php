<?php

namespace Siberfx\Typesense\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder;
use Siberfx\Typesense\Engines\TypesenseEngine;
use Siberfx\Typesense\Support\SearchAuditor;
use Siberfx\Typesense\Tests\Support\MemoryLogger;
use Siberfx\Typesense\Typesense;
use Typesense\Collection;
use Typesense\Documents;

class AuditedModel extends Model
{
    public function searchableAs(): string
    {
        return 'audited';
    }

    public function typesenseQueryBy(): array
    {
        return ['name'];
    }
}

trait SearchAuditHelpers
{
    protected function auditedEngine(?SearchAuditor $auditor): TypesenseEngine
    {
        $documents = $this->createStub(Documents::class);
        $documents->method('search')->willReturn(['found' => 3, 'hits' => []]);
        $collection = $this->createStub(Collection::class);
        $collection->method('getDocuments')->willReturn($documents);

        $typesense = $this->createStub(Typesense::class);
        $typesense->method('withCollection')->willReturnCallback(fn ($model, $operation) => $operation($collection));

        return new TypesenseEngine($typesense, [], $auditor);
    }
}

uses(SearchAuditHelpers::class);

afterEach(fn () => Container::setInstance(null));

test('each search is recorded with its query filter result count and user', function () {
    $container = new Container;
    $container->instance('auth', new class
    {
        public function id(): int
        {
            return 42;
        }
    });
    Container::setInstance($container);

    $logger = new MemoryLogger;
    $builder = (new Builder(new AuditedModel, 'invoice'))->where('tenant_id', 7);

    $results = $this->auditedEngine(new SearchAuditor($logger))->paginate($builder, 15, 2);

    expect($results['found'])->toBe(3);
    expect($logger->entries)->toHaveCount(1);
    expect($logger->entries[0]['message'])->toBe('Typesense search');
    expect($logger->entries[0]['context'])->toMatchArray([
        'collection' => 'audited',
        'q' => 'invoice',
        'query_by' => 'name',
        'filter_by' => 'tenant_id:=7',
        'page' => 2,
        'per_page' => 15,
        'found' => 3,
        'user_id' => 42,
    ]);
});

test('searches are not recorded without an auditor', function () {
    $results = $this->auditedEngine(null)->search(new Builder(new AuditedModel, 'invoice'));

    expect($results['found'])->toBe(3);
});

test('auditing is off unless enabled in config', function () {
    expect(SearchAuditor::fromConfig([]))->toBeNull();
    expect(SearchAuditor::fromConfig(['enabled' => 'false']))->toBeNull();
});
