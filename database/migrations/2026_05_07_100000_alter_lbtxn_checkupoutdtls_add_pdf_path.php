<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // PDF hasil dari lab luar — disimpan per detail (1 dtl = 1 order = 1 PDF).
        // Konsep: hasil lab luar tidak di-entry per-item ke labout_result/labout_normal,
        // melainkan upload PDF langsung. Path file disimpan di kolom pdf_path.
        // Guard: tabel Oracle lama — tidak ada di DB uji SQLite (php artisan test); tanpa guard
        // semua tes yang memakai database gagal di sini sebelum tesnya sendiri jalan.
        if (! Schema::hasTable('lbtxn_checkupoutdtls') || Schema::hasColumn('lbtxn_checkupoutdtls', 'pdf_path')) {
            return;
        }

        Schema::table('lbtxn_checkupoutdtls', function (Blueprint $table) {
            $table->string('pdf_path', 255)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('lbtxn_checkupoutdtls') || ! Schema::hasColumn('lbtxn_checkupoutdtls', 'pdf_path')) {
            return;
        }

        Schema::table('lbtxn_checkupoutdtls', function (Blueprint $table) {
            $table->dropColumn('pdf_path');
        });
    }
};
