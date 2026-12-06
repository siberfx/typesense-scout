<?php

namespace Siberfx\Typesense\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Facade;
use Siberfx\Typesense\Engines\TypesenseEngine;
use Siberfx\Typesense\Tests\Support\ArrayConfig;
use Siberfx\Typesense\Typesense;
use Typesense\Collection;

class SoftDeleteBatchModel extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    // Casting deleted_at would otherwise ask a database connection for the format.
    protected $dateFormat = 'Y-m-d H:i:s';

    public bool $softDeleteMetadataPushed = false;

    public static function fake(int $id, bool $trashed): self
    {
        $model = new self();
        $model->forceFill(['id' => $id, 'deleted_at' => $trashed ? '2026-12-01 00:00:00' : null]);

        return $model;
    }

    public function toSearchableArray(): array
    {
        return ['id' => (string) $this->id];
    }

    public function pushSoftDeleteMetadata(): void
    {
        $this->softDeleteMetadataPushed = true;
    }
}

trait SoftDeleteBatchHelpers
{
    /** @var array<int, array> */
    protected array $imported = [];

    protected function engineWithSoftDelete(bool $keepSoftDeleted): TypesenseEngine
    {
        $container = new Container();
        $container->instance('config', new ArrayConfig(['scout' => ['soft_delete' => $keepSoftDeleted]]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        $typesense = $this->createMock(Typesense::class);
        $collection = $this->createStub(Collection::class);
        $typesense->method('withCollection')->willReturnCallback(fn ($model, $operation) => $operation($collection));
        $typesense->method('importDocuments')->willReturnCallback(function ($collection, array $documents) {
            $this->imported = $documents;

            return collect();
        });

        return new TypesenseEngine($typesense, []);
    }
}

uses(SoftDeleteBatchHelpers::class);

afterEach(function () {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
});

test('a mixed batch skips only the trashed models when soft deletes are not kept', function () {
    // The first model is trashed: the decision must not be taken from it alone.
    $this->engineWithSoftDelete(false)->update(new EloquentCollection([
        SoftDeleteBatchModel::fake(1, true),
        SoftDeleteBatchModel::fake(2, false),
        SoftDeleteBatchModel::fake(3, true),
        SoftDeleteBatchModel::fake(4, false),
    ]));

    expect(array_column($this->imported, 'id'))->toBe(['2', '4']);
});

test('a mixed batch keeps every model with soft delete metadata when soft deletes are kept', function () {
    $models = [SoftDeleteBatchModel::fake(1, true), SoftDeleteBatchModel::fake(2, false)];

    $this->engineWithSoftDelete(true)->update(new EloquentCollection($models));

    expect(array_column($this->imported, 'id'))->toBe(['1', '2']);
    expect($models[0]->softDeleteMetadataPushed && $models[1]->softDeleteMetadataPushed)->toBeTrue();
});
