<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['upgrade_subjects', 'upgrade_unattested'] as $name) {
            Schema::create($name, static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->decimal('amount', 20, 2);
                $table->json('metadata');
                $table->timestamps();
            });
        }
    }
};
