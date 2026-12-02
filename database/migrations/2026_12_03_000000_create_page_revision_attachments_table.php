<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_revision_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('revision_id')
                ->constrained('page_revisions')
                ->cascadeOnDelete();
            $table->integer('attachment_id');
            $table->string('name');
            $table->string('path');
            $table->string('extension', 20);
            $table->boolean('external')->default(false);
            $table->integer('order');
            $table->integer('created_by');
            $table->integer('updated_by');
            $table->timestamps();

            $table->index('revision_id');
            $table->index('attachment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_revision_attachments');
    }
};
