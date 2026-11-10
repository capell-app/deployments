<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(TableName::resolve('deployment_publications')) && ! Schema::hasColumn(TableName::resolve('deployment_publications'), 'check_evidence_version')) {
            Schema::table(TableName::resolve('deployment_publications'), function (Blueprint $table): void {
                $table->unsignedSmallInteger('check_evidence_version')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(TableName::resolve('deployment_publications'), 'check_evidence_version')) {
            Schema::table(TableName::resolve('deployment_publications'), function (Blueprint $table): void {
                $table->dropColumn('check_evidence_version');
            });
        }
    }
};
