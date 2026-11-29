<?php

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['loyalty_balances' => 'points_balance', 'loyalty_transactions' => 'points', 'advance_order_payments' => 'points_to_earn'];

    public function up(): void
    {
        $this->checkValues('9223372036854775807');
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $definition = $blueprint->bigInteger($column);
                if ($column !== 'points') {
                    $definition->default(0);
                }
                $definition->change();
            });
        }
    }

    public function down(): void
    {
        $this->checkValues('9999999999');
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $definition = $blueprint->decimal($column, 12, 2);
                if ($column !== 'points') {
                    $definition->default(0);
                }
                $definition->change();
            });
        }
    }

    private function checkValues(string $maximum): void
    {
        foreach (self::COLUMNS as $table => $column) {
            foreach (DB::table($table)->select('id', $column)->orderBy('id')->cursor() as $row) {
                try {
                    $points = BigDecimal::of((string) $row->$column);
                    $points->toScale(0, RoundingMode::Unnecessary);
                    if ($points->isNegative() || $points->isGreaterThan($maximum)) {
                        throw new RuntimeException('Points outside range');
                    }
                } catch (Throwable $exception) {
                    throw new RuntimeException("Cannot convert {$table}.{$column}: invalid or fractional points at id {$row->id}. No values were rounded or changed.", 0, $exception);
                }
            }
        }
    }
};
