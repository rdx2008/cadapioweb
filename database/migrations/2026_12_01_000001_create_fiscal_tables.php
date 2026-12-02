<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('store_fiscal_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('store_id')->unique()->constrained();
            $table->boolean('enabled')->default(false);
            $table->string('environment', 12)->default('homologacao');
            $table->string('legal_name', 120)->nullable();
            $table->string('trade_name', 120)->nullable();
            $table->string('cnpj', 14)->nullable();
            $table->string('state_registration', 20)->nullable();
            $table->unsignedTinyInteger('tax_regime')->default(1);
            $table->string('street', 120)->nullable();
            $table->string('street_number', 20)->nullable();
            $table->string('complement', 60)->nullable();
            $table->string('district', 80)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('city_ibge_code', 7)->nullable();
            $table->string('state_code', 2)->nullable();
            $table->string('postcode', 8)->nullable();
            $table->string('phone', 14)->nullable();
            $table->string('csc_id', 6)->nullable();
            $table->text('csc')->nullable();
            $table->string('certificate_path')->nullable();
            $table->text('certificate_password')->nullable();
            $table->string('certificate_cnpj', 14)->nullable();
            $table->string('certificate_subject', 200)->nullable();
            $table->timestamp('certificate_valid_until')->nullable();
            $table->unsignedSmallInteger('series')->default(1);
            $table->unsignedInteger('next_number')->default(1);
            $table->string('emission_mode', 10)->default('manual');
            $table->timestamp('automatic_since')->nullable();
            $table->string('default_ncm', 8)->nullable();
            $table->string('default_cfop', 4)->default('5102');
            $table->unsignedTinyInteger('default_origin')->default(0);
            $table->string('default_icms_code', 3)->default('102');
            $table->decimal('default_icms_rate', 5, 2)->default(0);
            $table->string('default_pis_cst', 2)->default('49');
            $table->decimal('default_pis_rate', 7, 4)->default(0);
            $table->string('default_cofins_cst', 2)->default('49');
            $table->decimal('default_cofins_rate', 7, 4)->default(0);
            $table->string('default_unit', 6)->default('UN');
            $table->string('additional_info', 500)->nullable();
            $table->timestamp('last_status_check_at')->nullable();
            $table->boolean('last_status_ok')->nullable();
            $table->string('last_status_message', 300)->nullable();
            $table->timestamps();
        });
        Schema::create('product_fiscal_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('product_id')->unique()->constrained();
            $table->string('ncm', 8)->nullable();
            $table->string('cest', 7)->nullable();
            $table->string('cfop', 4)->nullable();
            $table->unsignedTinyInteger('origin')->nullable();
            $table->string('icms_code', 3)->nullable();
            $table->decimal('icms_rate', 5, 2)->nullable();
            $table->string('pis_cst', 2)->nullable();
            $table->decimal('pis_rate', 7, 4)->nullable();
            $table->string('cofins_cst', 2)->nullable();
            $table->decimal('cofins_rate', 7, 4)->nullable();
            $table->string('unit', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('fiscal_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('store_id')->constrained();
            $table->foreignId('order_id')->constrained();
            $table->uuid('request_key')->unique();
            $table->string('model', 2)->default('65');
            $table->string('environment', 12);
            $table->unsignedSmallInteger('series');
            $table->unsignedInteger('number');
            $table->string('status', 12)->default('pending');
            $table->string('access_key', 44)->nullable()->unique();
            $table->string('protocol', 20)->nullable();
            $table->string('status_code', 4)->nullable();
            $table->string('status_message', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('consumer_document', 14)->nullable();
            $table->string('consumer_name', 120)->nullable();
            $table->unsignedInteger('total_cents');
            $table->string('xml_path')->nullable();
            $table->string('authorized_xml_path')->nullable();
            $table->string('cancel_xml_path')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->string('cancel_protocol', 20)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['store_id', 'environment', 'model', 'series', 'number'], 'fiscal_documents_number_unique');
            $table->index(['tenant_id', 'status']);
            $table->index(['order_id']);
        });
        Schema::create('fiscal_document_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_document_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('code', 4)->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('created_at');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->index();
        });
        DB::table('order_items')->whereNotNull('reorder_entry')->orderBy('id')->each(function (object $item): void {
            $entry = json_decode($item->reorder_entry, true);
            $productId = is_array($entry) ? ($entry['entry']['product_id'] ?? null) : null;
            if (is_int($productId) || (is_string($productId) && ctype_digit($productId))) {
                DB::table('order_items')->where('id', $item->id)->update(['product_id' => (int) $productId]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('product_id'));
        Schema::dropIfExists('fiscal_document_events');
        Schema::dropIfExists('fiscal_documents');
        Schema::dropIfExists('product_fiscal_profiles');
        Schema::dropIfExists('store_fiscal_settings');
    }
};
