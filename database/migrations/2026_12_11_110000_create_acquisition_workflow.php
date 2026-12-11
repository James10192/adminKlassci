<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('acquisition_leads', function(Blueprint $table){
            $table->foreignId('assigned_to')->nullable()->constrained('saas_admins')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->index(['status','assigned_to']);
        });
        Schema::create('acquisition_lead_events', function(Blueprint $table){
            $table->id();
            $table->foreignUuid('lead_id')->constrained('acquisition_leads')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('saas_admins')->restrictOnDelete();
            $table->string('action',32);
            $table->string('previous_status',24);
            $table->string('next_status',24);
            $table->unsignedBigInteger('previous_owner')->nullable();
            $table->unsignedBigInteger('next_owner')->nullable();
            $table->unsignedInteger('revision');
            $table->timestamp('created_at');
            $table->unique(['lead_id','revision']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('acquisition_lead_events');
        Schema::table('acquisition_leads',function(Blueprint $table){
            $table->dropIndex(['status','assigned_to']);
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropColumn('revision');
        });
    }
};
