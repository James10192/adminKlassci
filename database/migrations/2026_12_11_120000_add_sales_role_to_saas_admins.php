<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('saas_admins',fn(Blueprint $table)=>$table->enum('role',['super_admin','support','billing','sales'])->default('support')->change());
    }
    public function down(): void {
        // Do not silently promote or demote existing commercial accounts.
        if (DB::table('saas_admins')->where('role','sales')->exists()) throw new RuntimeException('Des comptes commerciaux existent. Retrait manuel contrôlé requis.');
        Schema::table('saas_admins',fn(Blueprint $table)=>$table->enum('role',['super_admin','support','billing'])->default('support')->change());
    }
};
