<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('acquisition_leads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('request_key')->unique();
            $table->char('payload_digest',64);
            $table->string('product',40)->index();
            $table->string('status',24)->default('requested')->index();
            $table->text('contact_payload');
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('acquisition_leads'); }
};
