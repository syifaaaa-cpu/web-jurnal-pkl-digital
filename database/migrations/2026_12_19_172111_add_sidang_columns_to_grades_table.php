<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->decimal('sidang_presentasi', 5, 2)->nullable()->after('nilai_laporan');
            $table->decimal('sidang_materi', 5, 2)->nullable()->after('sidang_presentasi');
            $table->decimal('sidang_laporan', 5, 2)->nullable()->after('sidang_materi');
            $table->decimal('sidang_tanyajawab', 5, 2)->nullable()->after('sidang_laporan');
            $table->decimal('nilai_sidang', 5, 2)->nullable()->after('sidang_tanyajawab');
            $table->text('catatan_sidang')->nullable()->after('catatan_mentor');
        });
    }

    public function down(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->dropColumn([
                'sidang_presentasi',
                'sidang_materi',
                'sidang_laporan',
                'sidang_tanyajawab',
                'nilai_sidang',
                'catatan_sidang',
            ]);
        });
    }
};
