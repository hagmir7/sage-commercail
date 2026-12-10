<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Shipping;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Spatie\LaravelPdf\Facades\Pdf as FacadesPdf;

class ShippingController extends Controller
{


    private function generateReference(): string
    {
        $year    = now()->year;
        $last    = Shipping::whereYear('created_at', $year)->lockForUpdate()->count();
        $counter = str_pad($last + 1, 6, '0', STR_PAD_LEFT);
        return "CHL-{$counter}";
    }


    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'shipping_date'                   => 'required|date',
            'document_id'                     => 'required',
            'total_articles'                  => 'nullable|numeric',
            'user_id'                         => 'required|exists:users,id',
            'criteria'                        => 'nullable|array',
            'criteria.*.shipping_criteria_id' => 'required_with:criteria|exists:shipping_criterias,id',
            'criteria.*.status'               => 'required_with:criteria|string',
            'criteria.*.note'                 => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $documentId = str_contains($validated['document_id'], 'PL')
            ? Document::where('piece', $validated['document_id'])->value('id')
            : $validated['document_id'];

        // Only check the article count when total_articles is provided
        if (isset($validated['total_articles'])) {
            $count_lines = Document::find($documentId)
                ->lines()
                ->where('company_id', auth()->user()->company_id)
                ->count();

            if ($count_lines != (int) $validated['total_articles']) {
                return response()->json([
                    'message' => 'Nombre d’articles avec contrôle non conforme',
                ], 406);
            }
        }

        DB::beginTransaction();

        try {
            $shipping = Shipping::create([
                'code'            => $this->generateReference(),
                'shipping_date'   => $validated['shipping_date'],
                'document_id'     => $documentId,
                'user_id'         => $validated['user_id'],
                'validation_date' => now(),
            ]);

            if (!empty($validated['criteria'])) {
                $shipping->criteria()->createMany($validated['criteria']);
            }

            DB::table('document_companies')
                ->where('document_id', $shipping->document_id)
                ->where('company_id', auth()->user()->company_id)
                ->update(['status_id' => 14]);

            DB::table('lines')
                ->where('document_id', $shipping->document_id)
                ->where('company_id', auth()->user()->company_id)
                ->update(['status_id' => 14]);

            $document = Document::find($shipping->document_id);
            $document->companies()->syncWithoutDetaching([
                auth()->user()->company_id => [
                    'delivery_date' => now(),
                ],
            ]);

            DB::commit();

            return response()->json([
                'message'  => 'Shipping created successfully.',
                'shipping' => $shipping->load('criteria', 'document', 'user'),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to create shipping.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    public function print(Shipping $shipping)
    {
        $shipping->load('criteria.shippingCriteria', 'document', 'user');

        return FacadesPdf::view('pdfs.check-list', compact('shipping'))
            ->format('a4')
            ->margins(10, 10, 10, 10)
            ->footerHtml('
                <div style="
                    font-size: 15px;
                    text-align: center;
                    width: 100%;
                    color: #555;
                ">
                    © Ce document ne doit être ni reproduit ni communiqué sans l\'autorisation d\'INTERCOCINA
                </div>
            ')
            ->name("ncf_{$shipping->code}.pdf")
            ->download();
    }
}
