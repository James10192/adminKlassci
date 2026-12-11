<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::table('acquisition_outbox',function(Blueprint $table){
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('next_check_at')->nullable();
            $table->dateTime('last_checked_at')->nullable();
            $table->string('delivery_status',32)->nullable();
            $table->string('provider_updated_at',24)->nullable();
            $table->string('tracking_error',40)->nullable();
            $table->uuid('check_lease')->nullable();
            $table->index(['state','next_check_at']);
            $table->index('provider_id');
        });
    }
    public function down():void {
        Schema::table('acquisition_outbox',function(Blueprint $table){
            $table->dropIndex(['state','next_check_at']);
            $table->dropIndex(['provider_id']);
            $table->dropColumn(['submitted_at','next_check_at','last_checked_at','delivery_status','provider_updated_at','tracking_error','check_lease']);
        });
    }
};
