<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deployment_publications') && ! Schema::hasColumn('deployment_publications', 'check_evidence_version')) {
            Schema::table('deployment_publications', function (Blueprint $table): void {
                $table->unsignedSmallInteger('check_evidence_version')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('deployment_publications', 'check_evidence_version')) {
            Schema::table('deployment_publications', function (Blueprint $table): void {
                $table->dropColumn('check_evidence_version');
            });
        }
    }
};
