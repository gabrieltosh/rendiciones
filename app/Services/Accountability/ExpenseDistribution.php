<?php

namespace App\Services\Accountability;

use App\Models\AccountabilityDetail;
use App\Models\AccountabilityDetailLine;
use App\Models\AccountabilityDetailSplit;
use App\Models\DetailAccounts;
use App\Services\Sap\DistributionRules;
use Illuminate\Support\Collection;

/**
 * Reparto del gasto de un documento en varias líneas del asiento.
 *
 * Cada dimensión (Centro de Costo 1..5) puede repartirse entre varios códigos con su %.
 * Las líneas salen de combinar los repartos de todas las dimensiones (producto
 * cartesiano) y el % de cada línea es el producto de los % de sus códigos:
 *
 *   CC1: A 50 · B 50   y   CC2: X 30 · Y 70   →   A·X 15, A·Y 35, B·X 15, B·Y 35
 *
 * Con reparto, los centros de costo salen solo del reparto (una dimensión con un
 * único código al 100 % no multiplica las líneas); una dimensión sin códigos queda
 * vacía y no se usan los de Datos Contables. Cada línea puede tener su propia cuenta y glosa; si no, usa las del
 * documento. Solo se reparte la línea de gasto: impuestos y retenciones se calculan
 * como siempre sobre el total (DocumentLineCalculator).
 */
class ExpenseDistribution
{
    public const MAX_LINES = 50;

    /** Dimensión con la que se guarda en accountability_detail_splits el reparto entre cuentas. */
    public const ACCOUNT_DIMENSION = 0;

    /** Columna del documento / línea para cada número de dimensión. */
    public const DIMENSION_FIELDS = [
        1 => 'distribution_rule_one',
        2 => 'distribution_rule_second',
        3 => 'distribution_rule_three',
        4 => 'distribution_rule_four',
        5 => 'distribution_rule_five',
    ];

    /** Campo de la línea del asiento SAP para cada número de dimensión. */
    public const COSTING_FIELDS = [
        1 => 'CostingCode',
        2 => 'CostingCode2',
        3 => 'CostingCode3',
        4 => 'CostingCode4',
        5 => 'CostingCode5',
    ];

    /**
     * Reparto tal como llega del formulario, normalizado y ordenado por dimensión.
     *
     * @return array<int, array<int, array{code: string, percentage: float}>>
     */
    public static function normalize($splits): array
    {
        $result = [];
        foreach ((array) $splits as $dim => $entries) {
            $dim = (int) $dim;
            if (! isset(self::DIMENSION_FIELDS[$dim]) || ! is_array($entries)) {
                continue;
            }

            $rows = [];
            foreach ($entries as $entry) {
                $code = DistributionRules::code($entry['code'] ?? null);
                if ($code !== null) {
                    $rows[] = ['code' => $code, 'percentage' => round((float) ($entry['percentage'] ?? 0), 4)];
                }
            }

            if ($rows) {
                $result[$dim] = $rows;
            }
        }
        ksort($result);

        return $result;
    }

    /**
     * Reparto entre cuentas tal como llega del formulario: [{account, percentage}],
     * donde account es la clave del select ("código" o "código||alias").
     *
     * @return array<int, array{key: string, percentage: float}>
     */
    public static function normalizeAccounts($accountSplits): array
    {
        $rows = [];
        foreach ((array) $accountSplits as $entry) {
            $key = trim((string) (is_array($entry) ? ($entry['account'] ?? '') : ''));
            if ($key !== '') {
                $rows[] = ['key' => $key, 'percentage' => round((float) ($entry['percentage'] ?? 0), 4)];
            }
        }

        // Una sola cuenta al 100 % no es un reparto: el documento usa su cuenta
        return count($rows) > 1 ? $rows : [];
    }

    /**
     * Errores del reparto normalizado, por clave del formulario.
     *
     * @param  array  $accounts  reparto entre cuentas ya normalizado (normalizeAccounts)
     * @return array<string, string>
     */
    public static function errors(array $splits, array $accounts = []): array
    {
        $errors = [];
        if ($accounts) {
            $keys = array_column($accounts, 'key');
            $sum = round(array_sum(array_column($accounts, 'percentage')), 4);
            if (count($keys) !== count(array_unique($keys))) {
                $errors['account_splits'] = 'Tipo de gasto: hay una cuenta repetida en el reparto.';
            } elseif (min(array_column($accounts, 'percentage')) <= 0) {
                $errors['account_splits'] = 'Tipo de gasto: cada porcentaje debe ser mayor a 0.';
            } elseif (abs($sum - 100) > 0.01) {
                $errors['account_splits'] = "Tipo de gasto: el reparto suma {$sum} % y debe sumar 100 %.";
            }
        }

        return $errors + self::dimensionErrors($splits, $accounts);
    }

    private static function dimensionErrors(array $splits, array $accounts): array
    {
        $errors = [];
        foreach ($splits as $dim => $rows) {
            $codes = array_column($rows, 'code');
            if (count($codes) !== count(array_unique($codes))) {
                $errors["splits.$dim"] = "Centro de Costo $dim: hay un código repetido en el reparto.";

                continue;
            }

            foreach ($rows as $row) {
                if ($row['percentage'] <= 0) {
                    $errors["splits.$dim"] = "Centro de Costo $dim: cada porcentaje debe ser mayor a 0.";

                    continue 2;
                }
            }

            $sum = round(array_sum(array_column($rows, 'percentage')), 4);
            if (abs($sum - 100) > 0.01) {
                $errors["splits.$dim"] = "Centro de Costo $dim: el reparto suma {$sum} % y debe sumar 100 %.";
            }
        }

        $count = self::lineCount($splits, $accounts);
        if ($count > self::MAX_LINES) {
            $errors['splits'] = "El reparto genera {$count} líneas; el máximo es ".self::MAX_LINES.'.';
        }

        return $errors;
    }

    public static function lineCount(array $splits, array $accounts = []): int
    {
        if (! $splits && ! $accounts) {
            return 0;
        }

        return ($splits ? array_product(array_map('count', $splits)) : 1) * max(1, count($accounts));
    }

    /**
     * Líneas que resultan de combinar el reparto entre cuentas con los repartos de
     * todas las dimensiones.
     *
     * @param  array  $accounts  reparto entre cuentas ya normalizado (normalizeAccounts)
     * @return array<int, array{combination: string, account: ?string, codes: array<int, string>, percentage: float}>
     */
    public static function combinations(array $splits, array $accounts = []): array
    {
        $combos = $accounts
            ? array_map(fn ($row) => ['account' => $row['key'], 'codes' => [], 'percentage' => $row['percentage']], $accounts)
            : [['account' => null, 'codes' => [], 'percentage' => 100.0]];

        foreach ($splits as $dim => $rows) {
            $next = [];
            foreach ($combos as $combo) {
                foreach ($rows as $row) {
                    $next[] = [
                        'account' => $combo['account'],
                        'codes' => $combo['codes'] + [$dim => $row['code']],
                        'percentage' => $combo['percentage'] * $row['percentage'] / 100,
                    ];
                }
            }
            $combos = $next;
        }

        return array_map(fn ($combo) => [
            'combination' => self::combinationKey($combo['codes'], $combo['account']),
            'account' => $combo['account'],
            'codes' => $combo['codes'],
            'percentage' => round($combo['percentage'], 8),
        ], $combos);
    }

    /**
     * "0:6110|1:CC01|2:CC05": identifica una línea aunque se regenere el reparto.
     * El 0 es la cuenta (solo si el gasto se reparte entre cuentas).
     */
    public static function combinationKey(array $codes, ?string $account = null): string
    {
        ksort($codes);
        $parts = array_map(fn ($dim, $code) => "$dim:$code", array_keys($codes), $codes);
        if ($account !== null) {
            array_unshift($parts, self::ACCOUNT_DIMENSION.":$account");
        }

        return implode('|', $parts);
    }

    /**
     * Guarda el reparto del documento y regenera sus líneas. Sin reparto, el documento
     * vuelve a exportarse como una sola línea de gasto.
     *
     * @param  mixed  $splits  reparto por dimensión, como llega del formulario
     * @param  mixed  $lines  [{combination, account, concept}]: cuenta y glosa propias de cada línea
     * @param  mixed  $accountSplits  reparto entre cuentas [{account, percentage}], como llega del formulario
     */
    public static function sync(AccountabilityDetail $detail, $splits, $lines, $accountSplits = null): void
    {
        AccountabilityDetailSplit::where('accountability_detail_id', $detail->id)->delete();
        AccountabilityDetailLine::where('accountability_detail_id', $detail->id)->delete();

        $splits = self::normalize($splits);
        $accounts = self::normalizeAccounts($accountSplits);
        if (! $splits && ! $accounts) {
            return;
        }

        foreach ($accounts as $row) {
            [$code, $name] = self::resolveAccount($row['key'], $detail);
            AccountabilityDetailSplit::create([
                'accountability_detail_id' => $detail->id,
                'dimension' => self::ACCOUNT_DIMENSION,
                'code' => $code,
                'account_name' => $name,
                'percentage' => $row['percentage'],
            ]);
        }

        // Con reparto de centros de costo, estos salen solo del reparto: los de Datos
        // Contables no se usan. El documento guarda el primer código de cada dimensión
        // repartida (lo usan las líneas de impuestos y los listados) y deja vacías las demás.
        // Si solo se reparte entre cuentas, las líneas llevan los centros de costo del documento.
        if ($splits) {
            $first = array_fill_keys(self::DIMENSION_FIELDS, null);
            foreach ($splits as $dim => $rows) {
                $first[self::DIMENSION_FIELDS[$dim]] = $rows[0]['code'];
                foreach ($rows as $row) {
                    AccountabilityDetailSplit::create([
                        'accountability_detail_id' => $detail->id,
                        'dimension' => $dim,
                        'code' => $row['code'],
                        'percentage' => $row['percentage'],
                    ]);
                }
            }
            $detail->fill($first)->save();
        }

        $overrides = collect(is_array($lines) ? $lines : [])->keyBy('combination');
        foreach (self::combinations($splits, $accounts) as $combo) {
            $override = $overrides[$combo['combination']] ?? [];
            // Con reparto entre cuentas, la cuenta de la línea es la del reparto
            [$account, $accountName] = self::resolveAccount($combo['account'] ?? ($override['account'] ?? null), $detail);
            $concept = trim((string) ($override['concept'] ?? ''));

            $dims = [];
            foreach (self::DIMENSION_FIELDS as $dim => $field) {
                $dims[$field] = $splits ? ($combo['codes'][$dim] ?? null) : $detail->{$field};
            }

            AccountabilityDetailLine::create(array_merge([
                'accountability_detail_id' => $detail->id,
                'combination' => $combo['combination'],
                'percentage' => $combo['percentage'],
                'account' => $account,
                'account_name' => $accountName,
                'concept' => $concept === '' ? null : $concept,
            ], $dims));
        }
    }

    /**
     * Reparto y líneas en el formato del formulario de edición.
     *
     * @param  Collection  $accounts  opciones de cuenta del formulario (key, account_code, account_name)
     */
    public static function forForm(AccountabilityDetail $detail, Collection $accounts): array
    {
        $splits = [];
        $accountSplits = [];
        foreach ($detail->splits as $split) {
            if ($split->dimension === self::ACCOUNT_DIMENSION) {
                $accountSplits[] = [
                    'account' => self::accountKey($accounts, $split->code, $split->account_name),
                    'percentage' => $split->percentage,
                ];

                continue;
            }
            $splits[$split->dimension][] = ['code' => $split->code, 'percentage' => $split->percentage];
        }

        // El controlador de edición reemplaza account por la clave del select: se compara con el original.
        $docAccount = $detail->getOriginal('account');
        $docAccountName = $detail->getOriginal('account_name');
        $lines = $detail->lines->map(function ($line) use ($docAccount, $docAccountName, $accounts, $accountSplits) {
            // Con reparto entre cuentas la cuenta sale del reparto, no de la línea
            $own = ! $accountSplits && ($line->account !== $docAccount || $line->account_name !== $docAccountName);

            return [
                'combination' => $line->combination,
                // null: la línea usa la cuenta del documento (y la sigue si esta cambia)
                'account' => $own ? self::accountKey($accounts, $line->account, $line->account_name) : null,
                'concept' => $line->concept,
            ];
        })->values()->all();

        return ['splits' => (object) $splits, 'lines' => $lines, 'account_splits' => $accountSplits];
    }

    /** Clave del select de cuentas ("código" o "código||alias") para una cuenta guardada. */
    private static function accountKey(Collection $accounts, $code, $name): string
    {
        return $accounts->first(fn ($a) => $a->account_code === $code && $a->account_name === $name)?->key
            ?? ($name ? "$code||$name" : (string) $code);
    }

    /**
     * Líneas de gasto del asiento: el gasto del documento repartido por línea. El
     * redondeo se ajusta en la última para que la suma sea exacta.
     *
     * @return array<int, array>|null  null si el documento no está repartido
     */
    public static function expenseLines($detail, float $expense): ?array
    {
        $lines = collect($detail->lines ?? [])->values();
        if ($lines->isEmpty()) {
            return null;
        }

        $result = [];
        $assigned = 0.0;
        $last = $lines->count() - 1;
        foreach ($lines as $i => $line) {
            $amount = $i === $last
                ? round($expense - $assigned, 2)
                : round($expense * $line->percentage / 100, 2);
            $assigned += $amount;

            $costing = [];
            foreach (self::DIMENSION_FIELDS as $dim => $field) {
                $costing[self::COSTING_FIELDS[$dim]] = $line->{$field};
            }

            $result[] = [
                'account' => $line->account,
                'account_name' => $line->account_name,
                'amount' => $amount,
                'concept' => $line->concept,
                'costing' => $costing,
            ];
        }

        return $result;
    }

    /** Cuenta de la línea: la elegida (clave "código||alias" del formulario) o la del documento. */
    private static function resolveAccount(?string $key, AccountabilityDetail $detail): array
    {
        if (! $key) {
            return [$detail->account, $detail->account_name];
        }

        $parts = explode('||', $key, 2);
        $code = $parts[0];
        if (isset($parts[1])) {
            return [$code, $parts[1]];
        }

        $account = DetailAccounts::where('account_code', $code)->first();

        return [$code, $account->alias ?? $account->account_name ?? $code];
    }
}
