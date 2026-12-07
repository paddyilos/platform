<?php

namespace Ushahidi\Addons\Reporting;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Ushahidi\Modules\V5\Models\Post\Post;

/**
 * Liberia custom - Reporting and Early Warning module.
 *
 * Packaged as an addon (same auto-discovery as Addons/LiberiaSms) so it needs
 * no edits to stock files. See REPORTING.md at the repository root.
 */
class ServiceProvider extends BaseServiceProvider
{
    public function register()
    {
        $this->registerReadOnlyConnection();
    }

    /**
     * `reporting_ro`: same server and database as the default connection, but
     * with the read-only user from DB_REPORTING_USERNAME/PASSWORD when set.
     * Without them it falls back to the main credentials (development).
     */
    protected function registerReadOnlyConnection()
    {
        $default = config('database.default');
        $connection = config("database.connections.$default");
        $user = env('DB_REPORTING_USERNAME');
        if ($user) {
            $connection['username'] = $user;
            $connection['password'] = env('DB_REPORTING_PASSWORD');
        }
        $connection['username_is_read_only'] = (bool) $user;
        config(['database.connections.reporting_ro' => $connection]);
    }

    public function boot()
    {
        $this->recordStatusChangeActor();

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\AuditLocationsCommand::class,
                Console\AssignLocationsCommand::class,
                Console\RefreshCommand::class,
                Console\DetectSpikesCommand::class,
                Console\BacktestSpikesCommand::class,
                Console\RunSchedulesCommand::class,
            ]);
        }

        Route::prefix('api')
            ->middleware('api')
            ->namespace('Ushahidi\Addons\Reporting\Http')
            ->group(__DIR__ . '/routes.php');
    }

    /**
     * The incident_status_history triggers read @reporting_actor_id from the
     * database session. Set it around Eloquent saves that change a status so
     * the history shows who made the change. Writes that do not go through
     * Eloquent (V3, SMS intake, imports, raw SQL) leave it NULL, meaning
     * unknown or system.
     */
    protected function recordStatusChangeActor()
    {
        Post::saving(function (Post $post) {
            // A new report counts too: `draft` is the model's default, so it is
            // not "dirty" even though its first history row is about to be written.
            if (!$post->exists || $post->isDirty(['status', 'incident_status'])) {
                $this->setActor(Auth::id());
            }
        });

        // Always clear: a failed or no-op save must not leak the actor into
        // a later write on the same connection.
        Post::saved(function () {
            $this->setActor(null);
        });
    }

    protected function setActor($userId)
    {
        try {
            DB::statement('SET @reporting_actor_id = ?', [$userId]);
        } catch (\Throwable $e) {
            \Log::warning('Reporting: could not set status history actor: ' . $e->getMessage());
        }
    }
}
