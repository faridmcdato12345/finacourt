<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_payout_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_payout_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('disk', 40);
            $table->string('path', 500)->unique();
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['partner_payout_id', 'created_at'], 'partner_payout_evidence_payout_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_payout_evidence');
    }
};
