<?php

namespace App\Http\Requests;

use App\Models\SupplierNonConformity;
use Illuminate\Foundation\Http\FormRequest;

class UpdateNcfStep4Request extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $ncf = SupplierNonConformity::find($this->route('id'));

        // Already saved → don't re-validate against today (it may now be in the past)
        $dateRules = $ncf?->date_previsionnelle
            ? ['nullable', 'date']
            : ['required', 'date', 'after_or_equal:today'];

        return [
            'causes_probables'              => 'required|string|max:5000',
            'cause_principale'              => 'required|string|max:5000',
            'action_corrective'             => 'required|string|max:5000',
            'responsable_action_corrective' => 'required|string|max:255',
            'date_previsionnelle'           => $dateRules,
        ];
    }
}