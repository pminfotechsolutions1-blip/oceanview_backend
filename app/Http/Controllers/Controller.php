<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Resolve the bank/account ID or string from request inputs.
     * Handles filtering out falsy values like '0', 0, or empty strings.
     */
    protected function resolveBank($validated, \Illuminate\Http\Request $request, $default = null)
    {
        $bankValue = null;
        $possibleValues = [
            $validated['bank'] ?? null,
            $validated['bank_name'] ?? null,
            $validated['account_name'] ?? null,
            $request->input('bank'),
            $request->input('bank_name'),
            $request->input('account_name'),
        ];
        
        foreach ($possibleValues as $val) {
            if ($val !== null) {
                $valStr = trim((string)$val);
                if ($valStr !== '' && $valStr !== '0') {
                    $bankValue = $val;
                    break;
                }
            }
        }
        
        if ($bankValue === null) {
            if ($request->has('bank') || $request->has('account_name') || $request->has('bank_name')) {
                return null;
            }
            return $default;
        }

        if (!is_numeric($bankValue)) {
            $acc = \App\Models\AccountName::whereRaw('LOWER(account_name) = ?', [strtolower(trim($bankValue))])->first();
            if ($acc) {
                return $acc->id;
            }
        }
        
        return $bankValue;
    }
}

