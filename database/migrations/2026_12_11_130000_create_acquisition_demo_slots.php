<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('acquisition_demo_slots',function(Blueprint $table){
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('saas_admins')->restrictOnDelete();
            $table->dateTime('starts_at');
            $table->string('state',16)->default('open');
            $table->foreignUuid('lead_id')->nullable()->unique()->constrained('acquisition_leads')->restrictOnDelete();
            $table->unique(['owner_id','starts_at']);
            $table->index(['owner_id','state','starts_at']);
            $table->timestamps();
        });
        Schema::create('acquisition_demo_events',function(Blueprint $table){
            $table->id();
            $table->foreignUuid('slot_id')->constrained('acquisition_demo_slots')->restrictOnDelete();
            $table->foreignUuid('lead_id')->nullable()->constrained('acquisition_leads')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('saas_admins')->restrictOnDelete();
            $table->string('action',16);
            $table->timestamp('created_at');
            $table->index(['lead_id','created_at']);
        });
    }
    public function down():void {
        Schema::dropIfExists('acquisition_demo_events');
        Schema::dropIfExists('acquisition_demo_slots');
    }
};
