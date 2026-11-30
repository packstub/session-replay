<?php

namespace Packstub\SessionReplay\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Throwable;

/**
 * A morphTo whose related model keeps its own connection. Laravel hands a model that declares none the parent's,
 * which is session-replay.storage.connection here: in a database-per-tenant app the users would be looked up in the
 * central database. Without a connection of its own the model stays on the default one, where the app's auth finds it.
 *
 * Where the person cannot be reached from here at all (users in each tenant's database, read from a central console
 * with no tenant initialised: the table is missing from the default connection, or the model's own tenant connection
 * has no database to open), the person is not found instead of the page failing: lists name them by key, or by the
 * app's own label. Any other error is thrown as usual.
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
        } catch (Throwable $exception) {
            return $this->unreachable($this->getRelated()) ? null : throw $exception;
        }
    }

    protected function getResultsByType($type)
    {
        try {
            return parent::getResultsByType($type);
        } catch (Throwable $exception) {
            return $this->unreachable($this->createModelByType($type))
                ? $this->createModelByType($type)->newCollection()
                : throw $exception;
        }
    }

    /**
     * Whether the person cannot be reached from here: their connection does not open (a tenant connection with no
     * database outside a tenant), or their table is not on it. Asked only after the query failed.
     */
    protected function unreachable(Model $model): bool
    {
        try {
            $connection = $model->getConnection();
            $connection->getPdo();
        } catch (Throwable) {
            return true;
        }

        try {
            return ! $connection->getSchemaBuilder()->hasTable($model->getTable());
        } catch (Throwable) {
            return false;
        }
    }
}
