<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE tryouts MODIFY COLUMN type VARCHAR(50) NULL DEFAULT 'free'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE tryouts MODIFY COLUMN type ENUM('general', 'akbar', 'adidaya') NULL DEFAULT 'general'");
    }
};