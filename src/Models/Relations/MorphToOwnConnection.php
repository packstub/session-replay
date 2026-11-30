<?php

namespace Packstub\SessionReplay\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A morphTo whose related model keeps its own connection. Laravel hands a model that declares none the parent's,
 * which is session-replay.storage.connection here: in a database-per-tenant app the users would be looked up in the
 * central database. Without a connection of its own the model stays on the default one, where the app's auth finds it.
 *
 * Where the related table is not on that connection at all (users in each tenant's database, read from a central
 * console with no tenant initialised), the person is not found instead of the page failing: lists name them by key,
 * or by the app's own label. Any other database error is thrown as usual.
 *
 * @internal
 */
class MorphToOwnConnection extends MorphTo
{
    public function createModelByType($type)
    {
        $class = Model::getActualClassNameForMorph($type);

        return new $class;
    }

    public function getResults()
    {
        try {
            return parent::getResults();
        } catch (QueryException $exception) {
            return $this->unreachable($this->getRelated(), $exception) ? null : throw $exception;
        }
    }

    protected function getResultsByType($type)
    {
        try {
            return parent::getResultsByType($type);
        } catch (QueryException $exception) {
            return $this->unreachable($this->createModelByType($type), $exception)
                ? $this->createModelByType($type)->newCollection()
                : throw $exception;
        }
    }

    /** Whether the model's table is missing from its connection; asked only after a query failed. */
    protected function unreachable(Model $model, QueryException $exception): bool
    {
        try {
            return ! Schema::connection($model->getConnectionName())->hasTable($model->getTable());
        } catch (Throwable) {
            return false;
        }
    }
}
