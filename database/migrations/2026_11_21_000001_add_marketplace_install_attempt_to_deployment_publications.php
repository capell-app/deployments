<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Links a publication to the Marketplace install attempt that handed it over,
 * so a failed, timed-out or closed publication can fail the attempt that is
 * waiting for its deploy. No foreign key: the attempts table belongs to
 * Marketplace and may be pruned on its own schedule.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = TableName::resolve('deployment_publications');

        if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'marketplace_install_attempt_id')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->unsignedBigInteger('marketplace_install_attempt_id')->nullable()->index(
                    TableName::namedIndex('deployment_publications', 'deployment_publications_marketplace_attempt_index'),
                );
            });
        }
    }

    public function down(): void
    {
        $table = TableName::resolve('deployment_publications');

        if (Schema::hasColumn($table, 'marketplace_install_attempt_id')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropIndex(TableName::namedIndex('deployment_publications', 'deployment_publications_marketplace_attempt_index'));
                $blueprint->dropColumn('marketplace_install_attempt_id');
            });
        }
    }
};
