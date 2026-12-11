<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void{
        Schema::table('acquisition_demo_events',fn(Blueprint $table)=>$table->unsignedBigInteger('actor_id')->nullable()->change());
        Schema::create('acquisition_demo_invitations',function(Blueprint $table){
            $table->uuid('id')->primary();
            $table->foreignUuid('lead_id')->unique()->constrained('acquisition_leads')->restrictOnDelete();
            $table->foreignId('issued_by')->constrained('saas_admins')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->char('token_hash',64)->unique();
            $table->text('secret_cipher')->nullable();
            $table->string('event_key',120)->unique();
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
        });
    }
    public function down():void{
        if(DB::table('acquisition_demo_events')->whereNull('actor_id')->exists())throw new RuntimeException('Réservations prospect existantes : rollback contrôlé requis.');
        Schema::dropIfExists('acquisition_demo_invitations');
        Schema::table('acquisition_demo_events',fn(Blueprint $table)=>$table->unsignedBigInteger('actor_id')->nullable(false)->change());
    }
};
