<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* A person merges each pull request, so every connection opens one and waits. */
return new class extends Migration
{
    public function up(): void
    {
        $table = TableName::resolve('deployment_connections');

        if (! Schema::hasTable($table)) {
            return;
        }

        DB::table($table)->where('install_policy', 'pr_auto_merge')->update(['install_policy' => 'pr_manual_review']);
        $this->defaultTo($table, 'pr_manual_review');
    }

    public function down(): void
    {
        $table = TableName::resolve('deployment_connections');

        if (Schema::hasTable($table)) {
            $this->defaultTo($table, 'pr_auto_merge');
        }
    }

    private function defaultTo(string $table, string $policy): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($policy): void {
            $blueprint->string('install_policy')->default($policy)->change();
        });
    }
};
