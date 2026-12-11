<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void{
        Schema::create('acquisition_outbox',function(Blueprint $table){
            $table->id();
            $table->foreignUuid('lead_id')->constrained('acquisition_leads')->restrictOnDelete();
            $table->foreignUuid('slot_id')->nullable()->constrained('acquisition_demo_slots')->restrictOnDelete();
            $table->foreignId('demo_event_id')->nullable()->constrained('acquisition_demo_events')->restrictOnDelete();
            $table->string('kind',24);
            $table->string('event_key',120)->unique();
            $table->string('state',24)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('available_at');
            $table->dateTime('expires_at');
            $table->string('provider_id',191)->nullable();
            $table->string('provider_status',32)->nullable();
            $table->string('error_code',40)->nullable();
            $table->timestamps();
            $table->index(['state','available_at','id']);
        });
    }
    public function down():void{Schema::dropIfExists('acquisition_outbox');}
};
