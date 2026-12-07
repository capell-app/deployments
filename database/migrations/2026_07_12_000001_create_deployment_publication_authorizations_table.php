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
        Schema::create(TableName::resolve('deployment_publication_authorizations'), function (Blueprint $table): void {
            $table->id();
            $table->string('operation_id')->unique(TableName::index('deployment_publication_authorizations', 'operation_id', 'unique'));
            $table->string('actor_id')->index();
            $table->string('composer_package');
            $table->string('constraint');
            $table->text('repository_url')->nullable();
            $table->string('authorization_proof', 64);
            $table->dateTime('authorized_at');
            $table->dateTime('expires_at')->index();
            $table->dateTime('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('deployment_publication_authorizations'));
    }
};
