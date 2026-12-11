<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void{
        Schema::create('acquisition_pilots',function(Blueprint $table){
            $table->uuid('id')->primary();
            $table->foreignUuid('lead_id')->unique()->constrained('acquisition_leads')->restrictOnDelete();
            $table->foreignId('proposed_by')->constrained('saas_admins')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('saas_admins')->restrictOnDelete();
            $table->string('state',16)->default('proposed');
            $table->string('metric',32);
            $table->unsignedInteger('target');
            $table->text('scope_cipher');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->index(['state','ends_on']);
        });
        Schema::create('acquisition_pilot_events',function(Blueprint $table){
            $table->id();
            $table->foreignUuid('pilot_id')->constrained('acquisition_pilots')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('saas_admins')->restrictOnDelete();
            $table->string('action',24);
            $table->unsignedInteger('revision');
            $table->string('checkpoint',16)->nullable();
            $table->unsignedInteger('observed')->nullable();
            $table->string('assessment',16)->nullable();
            $table->timestamp('created_at');
            $table->unique(['pilot_id','revision']);
            $table->index(['pilot_id','checkpoint']);
        });
    }
    public function down():void {
        Schema::dropIfExists('acquisition_pilot_events');
        Schema::dropIfExists('acquisition_pilots');
    }
};
