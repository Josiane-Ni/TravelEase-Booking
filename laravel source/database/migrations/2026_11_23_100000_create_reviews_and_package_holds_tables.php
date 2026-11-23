<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Create reviews table
        Schema::create('reviews', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('target_type', 30)->index(); // 'flight', 'hotel', 'package'
            $t->unsignedBigInteger('target_id')->index();
            $t->unsignedTinyInteger('rating'); // 1-5
            $t->text('comment');
            $t->timestamps();
        });

        // 2. Add package_id to inventory_holds
        Schema::table('inventory_holds', function (Blueprint $t): void {
            if (! Schema::hasColumn('inventory_holds', 'package_id')) {
                $t->foreignId('package_id')->nullable()->after('room_type_id')->constrained()->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('inventory_holds', function (Blueprint $t): void {
            if (Schema::hasColumn('inventory_holds', 'package_id')) {
                $t->dropForeign(['package_id']);
                $t->dropColumn(['package_id']);
            }
        });

        Schema::dropIfExists('reviews');
    }
};
