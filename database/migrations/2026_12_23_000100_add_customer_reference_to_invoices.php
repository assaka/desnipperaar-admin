<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Het kenmerk van de klant zelf, meestal een PO-nummer. Komt op de factuur in
 * het blok Aan, zodat de boekhouding van de klant hem kan koppelen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('customer_reference')->nullable()->after('customer_city');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('customer_reference');
        });
    }
};
