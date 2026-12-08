<?php

use App\Domain\Epay\PaymentCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The code an owner types at an EasyPay desk (ePay "IDN"): short, numeric, with a check digit, unique inside the building.
        Schema::table('units', function (Blueprint $table) {
            $table->string('payment_code', 12)->nullable()->after('number');
            $table->unique(['building_id', 'payment_code']);
        });

        $taken = [];
        foreach (DB::table('units')->select('id', 'building_id')->orderBy('id')->cursor() as $unit) {
            do {
                $code = PaymentCode::random();
            } while (isset($taken[$unit->building_id][$code]));

            $taken[$unit->building_id][$code] = true;
            DB::table('units')->where('id', $unit->id)->update(['payment_code' => $code]);
        }

        // One ePay merchant (the етажна собственост has its own БУЛСТАТ, contract and bank account) per building.
        Schema::create('epay_merchants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->string('merchant_id', 8)->unique();      // КИН (MERCHANTID), issued by ePay; ePay's requests carry only this
            $table->text('secret');                          // encrypted; the 64-character "секретна дума"
            $table->foreignUuid('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete(); // where ePay pays the collected sums out
            $table->boolean('active')->default(false);
            $table->timestamps();

            $table->unique('building_id');
        });

        // Every payment notification ePay sent. "Cannot be refused", repeated until answered, identified by TID: this table is the idempotency key.
        Schema::create('epay_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('epay_merchant_id')->constrained('epay_merchants')->cascadeOnDelete();
            $table->string('tid', 40);
            $table->string('type', 10);
            $table->string('idn', 64);
            $table->bigInteger('amount_minor');
            $table->timestamp('paid_at')->nullable();
            $table->string('invoices', 490)->nullable();
            $table->string('status', 12);                    // applied | unmatched
            $table->foreignUuid('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->json('payload');
            $table->timestamps();

            $table->unique(['epay_merchant_id', 'tid']);
            $table->index(['tenant_id', 'status']);
        });

        // ePay pays the collected sums out in one transfer, minus its fee: this ties that bank row to the payments it covers.
        Schema::create('epay_settlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_transaction_id')->unique()->constrained('bank_transactions')->cascadeOnDelete();
            $table->bigInteger('gross_minor');
            $table->bigInteger('fee_minor')->default(0);
            $table->foreignUuid('expense_id')->nullable()->constrained('expenses')->nullOnDelete();
            $table->foreignUuid('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignUuid('epay_settlement_id')->nullable()->after('bank_transaction_id')->constrained('epay_settlements')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('epay_settlement_id');
        });
        Schema::dropIfExists('epay_settlements');
        Schema::dropIfExists('epay_notifications');
        Schema::dropIfExists('epay_merchants');
        Schema::table('units', function (Blueprint $table) {
            $table->dropUnique(['building_id', 'payment_code']);
            $table->dropColumn('payment_code');
        });
    }
};
