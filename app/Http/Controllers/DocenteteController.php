<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\Docentete;
use App\Models\Docligne;
use App\Models\Document;
use App\Models\Line;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Carbon;
use App\Http\Controllers\SellController;
use App\Models\ArticleStock;
use App\Models\Compte;
use App\Models\Emplacement;
use App\Models\Palette;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use App\Services\StockService;
use Illuminate\Support\Facades\Auth;
use function Symfony\Component\Clock\now;

class DocenteteController extends Controller
{

    protected StockMovementService $stockMovementService;
    protected StockService $stockService;


    public function __construct(
        StockMovementService $stockMovementService,
        StockService $stockService
    ) {
        $this->stockMovementService = $stockMovementService;
        $this->stockService = $stockService;
    }


    public function preparation(Request $request)
    {
        $user_roles = auth()->user()->roles()->pluck('name', 'id');

        return $user_roles;

        if ($user_roles->isEmpty()) {
            return response()->json([]);
        }
        $documents = Document::whereHas('docentete')->whereHas("lines", function ($query) use ($user_roles) {
            $line = $query->where("company_id", auth()->user()->company_id)
                ->whereIn('status_id', [1, 2, 3, 4, 5, 6, 7, 8, 9]);

            $common = array_intersect($user_roles->toArray(), ['fabrication', 'montage', 'preparation_cuisine', 'preparation_trailer', 'magasinier']);
            if (!empty($common)) {
                $line = $query->whereIn("role_id", $user_roles->keys());
            }
            return $line;
        });

        $query = Docentete::with(['document.status', 'document.companies'])

            ->select([
                'DO_Reliquat',
                'DO_Piece',
                'DO_Ref',
                'DO_Tiers',
                'cbMarq',
                'DO_Date',
                'DO_DateLivr',
                'DO_Expedit'
            ])
            ->whereIn("DO_Piece", $documents->pluck('piece'))
            ->orderByDesc("cbCreation")
            ->where('DO_Domaine', 0)
            ->where('DO_Statut', 1);


        if ($request->has('status')) {
            $query->where('DO_Type', $request->type);
        } else {
            $query->where('DO_Type', 1);
        }

        if ($request->has('search') && $request->search !== '') {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('DO_Reliquat', 'like', "%$search%")
                    ->orWhere('DO_Piece', 'like', "%$search%")
                    ->orWhere('DO_Ref', 'like', "%$search%")
                    ->orWhere('DO_Tiers', 'like', "%$search%");
            });
        }

        $results = $query->paginate(20);

        return response()->json($results);
    }



    // Complation Fabriation & Montage
    public function complation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'lines' => 'required|array'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = auth()->user();

        // Map each line-role to its Line-table columns, its pivot columns,
        // and the action_name recorded on the user_lines pivot.
        $roleConfig = [
            'fabrication' => [
                'line_at' => 'fabricated_at',
                'line_by' => 'fabricated_by',
                'pivot_at' => 'fabricated_at',
                'pivot_by' => 'fabricated_by',
                'action_name' => 'Fabrication',
                'status_id' => 7,
            ],
            'montage' => [
                'line_at' => 'montage_at',
                'line_by' => 'montage_by',
                'pivot_at' => 'montage_at',
                'pivot_by' => 'montage_by',
                'action_name' => 'Montage',
                'status_id' => 7,
            ],
            'peinture' => [
                'line_at' => 'peinture_at',
                'line_by' => 'peinture_by',
                'pivot_at' => 'peinture_at',
                'pivot_by' => 'peinture_by',
                'action_name' => 'Peinture',
                'status_id' => 7
            ],
        ];

        $userRole = collect($roleConfig)->keys()->first(fn($role) => $user->hasRole($role));

        if ($userRole === null) {
            return response()->json(['message' => 'User has no permitted line role.'], 403);
        }

        $config = $roleConfig[$userRole];

        foreach ($request->lines as $lineId) {
            $line = Line::find($lineId);

            if (!$line) {
                continue; // or collect an error — see note below
            }

            $line->update([
                'role_id'          => $line->next_role_id ? $line->next_role_id : null,
                'next_role_id'     => null,
                $config['line_by'] => auth()->id(),
                $config['line_at'] => now(),
                'status_id'        => $line->next_role_id ? 7 : $config['status_id'],
            ]);

            auth()->user()->lines()->syncWithoutDetaching([
                $line->id => ['action_name' => $config['action_name']],
            ]);

            $document = Document::where('piece', $request->piece)->first();

            if ($document) {
                $document->companies()->syncWithoutDetaching([
                    auth()->user()->company_id => [
                        $config['pivot_at'] => now(),
                        $config['pivot_by'] => auth()->id(),
                    ],
                ]);
            }

            $this->stockMovmentInser($line->ref, $line?->docligne?->DL_Qte);
        }

        return response()->json($request->all(), 200);
    }


    public function stockMovmentInser($article_code, $qte)
    {
        try {
            $emplac_code = intval(auth()->user()->company_id) == 1 ? "K-3P" : "K-3SP";

            $emplacement = Emplacement::where("code", $emplac_code)->first();
            if (!$emplacement) {
                throw new \Exception("Emplacement $emplac_code not found");
            }

            $article = ArticleStock::where('code', $article_code)->first();
            if (!$article) {
                throw new \Exception("Article {$article_code} not found");
            }

            DB::beginTransaction();

            StockMovement::create([
                'code_article'     => $article_code,
                'designation'      => $article->description,
                'emplacement_id'   => $emplacement->id,
                'movement_type'    => "IN",
                'article_stock_id' => $article->id,
                'quantity'         => $qte,
                'moved_by'         => auth()->id(),
                'company_id'       => auth()->user()->company_id,
                'movement_date'    => now(),
            ]);

            $this->stockMovementService->stockInsert($emplacement, $article, $qte);
            DB::commit();
            return true;
        } catch (\Throwable $th) {
            DB::rollBack();
            \Log::alert($th->getMessage());
            \Log::alert("Transfer de fabrication error " . $article_code);
            return false;
        }
    }


    public function start(Request $request)
    {

        $validator = Validator::make(
            $request->all(),
            [
                'complation_date' => 'required|date|after_or_equal:today',
                'lines' => 'required|array'
            ],
            [
                'complation_date.after_or_equal' => 'La date de complétion doit être égale ou postérieure à aujourd\'hui.',
            ],
            [
                'complation_date' => 'date de complétion',
                'piece' => "Le numéro de document n'est pas valide"
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors(),
                'message' => $validator->errors()->first()
            ], 422);
        }

        $user = auth()->user();

        if (!($user->hasRole("fabrication") || $user->hasRole("montage") || $user->hasRole("peinture"))) {
            return response()->json(['error' => "You have no access"], 500);
        }

        // 🔥 Get all lines with documents
        $lines = Line::whereIn('id', $request->lines)
            ->with('document')
            ->get();

        if ($lines->isEmpty()) {
            return response()->json(['error' => 'No lines found'], 404);
        }

        // 🔥 Update each document ONLY ONCE
        $documents = $lines->pluck('document')->filter()->unique('id');

        foreach ($documents as $document) {
            $document->update([
                'complation_date' => $request->complation_date
            ]);

            $document->companies()->syncWithoutDetaching([
                auth()->user()->company_id => [
                    'complation_date' => $request->complation_date
                ],
            ]);
        }


        if ($user->hasRole("fabrication")) {
            $statusId = 3;
        } elseif ($user->hasRole("montage")) {
            $statusId = 5;
        } elseif ($user->hasRole("peinture")) {
            $statusId = 6;
        }

        foreach ($lines as $line) {
            $line->update([
                'complation_date' => $request->complation_date,
                'status_id' => $user->hasRole("fabrication") ? 3 : 5
            ]);
        }

        return response()->json([
            'message' => "Date updated successfully"
        ]);
    }

    public function commercial(Request $request)
    {
        $query = Docentete::with(['document.status', 'document.companies'])
            ->select([
                'DO_Reliquat',
                'DO_Piece',
                'DO_Ref',
                'DO_Tiers',
                'cbMarq',
                'DO_Date',
                'DO_DateLivr',
                'DO_Expedit'
            ])
            ->orderByDesc('cbCreation')
            ->where('DO_Domaine', 0)
            ->where(function ($q) {
                $q->where(function ($sub) {
                    // DO_Statut = 1 AND (no document OR status_id <= 7)
                    $sub->where('DO_Statut', 1)
                        ->where(function ($inner) {
                            $inner->whereDoesntHave('document')
                                ->orWhereHas('document', function ($doc) {
                                    $doc->where('status_id', '<=', 7);
                                });
                        });
                })
                    ->orWhere(function ($sub) {
                        // OR (DO_Statut != 1 AND has document with status_id <= 7)
                        $sub->where('DO_Statut', '!=', 1)
                            ->whereHas('document', function ($doc) {
                                $doc->where('status_id', '<=', 7);
                            });
                    });
            })
            ->where(function ($q) {
                $q->where('DO_Type', 1)
                    ->orWhere(function ($sub) {
                        $sub->where('DO_Type', 2)
                            ->whereHas('document');
                    });
            });

        $query->with('document.status');

        if (isset($request->status)) {
            if ($request->status == "0") {
                $query->whereDoesntHave('document');
            } elseif ($request->status == 1) {
                $query->whereHas('document', function ($q) {
                    $q->where('status_id', '>=', 1)
                        ->where('status_id', '<=', 7);
                });
            } else if ($request->status == 2) {
                $query->whereHas('document', function ($q) {
                    $q->where('status_id', '>=', 2)
                        ->where('status_id', '<=', 7);
                });
            } else {
                $query->whereHas('document', function ($q) use ($request) {
                    $q->where('status_id', $request->status)
                        ->where('status_id', '<=', 7);
                });
            }
        }

        if ($request->filled('date')) {
            $dates = explode(',', $request->date, 2);
            $start = Carbon::parse(urldecode($dates[0]))->startOfDay();
            $end = Carbon::parse(urldecode($dates[1] ?? $dates[0]))->endOfDay();

            $query->where(function ($query) use ($start, $end) {
                $query->whereDate('cbCreation', '>=', $start)
                    ->whereDate('cbCreation', '<=', $end);
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('DO_Ref', 'like', "%{$search}%")
                    ->orWhere('DO_Piece', 'like', "%{$search}%")
                    ->orWhere('DO_Tiers', 'like', "%{$search}%")
                    ->orWhere('DO_Reliquat', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('DO_Type', $request->type);
        }

        // Faster pagination without total counts
        $results = $query->simplePaginate(100);

        return response()->json($results);
    }



    // Controller & Validation List
    public function validation(Request $request)
    {
        $query = Document::with([
            'companies',
            'docentete:cbMarq,DO_Date,DO_DateLivr,DO_Reliquat'
        ])
            ->whereHas('lines', function ($query) {
                $query->where('company_id', auth()->user()->company_id);
            })
            ->whereHas('companies', function ($query) {
                $query->whereIn('document_companies.status_id', [8, 9, 10]);
            });

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('ref', 'like', "%$search%")
                    ->orWhere('piece', 'like', "%$search%")
                    ->orWhere('client_id', 'like', "%$search%");
            });
        }

        $documents = $query->orderBy('status_id', 'desc')->paginate(20);

        return response()->json($documents);
    }



    public function validatePartial(Request $request, $piece)
    {
        if (!$request->user()->hasRole('preparation')) {
            return response()->json(["message" => "L'utilisateur n'est pas autorisé"], 401);
        }

        $lineData = $request->lines;
        $lineIds = [];
        $quantities = [];

        if (is_array($lineData) && !empty($lineData)) {
            if (is_array($lineData[0]) && isset($lineData[0]['line_id'])) {
                foreach ($lineData as $item) {
                    $lineIds[] = $item['line_id'];
                    $quantities[$item['line_id']] = $item['quantity'];
                }
            } else {
                // Old format - just array of line IDs
                $lineIds = $lineData;
            }
        }

        $lines = Line::whereIn('id', $lineIds)->get();



        $invalidLine = $lines->first(function ($line) {
            return !in_array($line->status_id, [8, 9, 10]);
        });



        if ($invalidLine) {
            return response()->json([
                'message' => "Article {$invalidLine->ref} n'a pas un status valide."
            ], 422);
        }

        $invalidQte = $lines->first(function ($line) {
            $qte = (float) ($line->docligne->DL_QteBL ?? 0);
            return $qte <= 0;
        });

        if ($invalidQte) {
            return response()->json([
                'message' => "L'article {$invalidQte->ref} n'a pas une quantité valide."
            ], 422);
        }

        if ($invalidQte) {
            return response()->json([
                'message' => "L'article {$invalidQte->ref} n'a pas une quantité valide."
            ], 422);
        }

        $document = Document::where('piece', $piece)->first();

        if (!$document) {
            return response()->json(["message" => "Le document n'existe pas"], 404);
        }

        DB::transaction(function () use ($document, $lines) {

            $new_document = Document::updateOrCreate(
                [
                    'piece' => $document->piece,
                    'status_id' => 11,
                ],
                [
                    'type' => $document->type,
                    'ref' => $document->ref,
                    'expedition' => $document->expedition,
                    'transfer_by' => $document->transfer_by,
                    'validated_by' => auth()->id(),
                    'controlled_by' => $document->controlled_by,
                    'client_id' => $document->client_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            $palettes = [];

            foreach ($lines as $line) {

                $line->update([
                    'quantity_prepare' => floatval($line->docligne->DL_QteBL),
                ]);

                if (floatval($line->docligne->EU_Qte) == floatval($line->docligne->DL_QteBL)) {

                    $line->update([
                        'status_id' => 11,
                        'document_id' => $new_document->id,
                    ]);
                } else {

                    $line->update([
                        'status_id' => 8
                    ]);

                    Line::create([
                        'ref' => $line->ref,
                        'quantity' => $line->quantity,
                        'design' => $line->design,
                        'dimensions' => $line->dimensions,
                        'document_id' => $new_document->id,
                        'docligne_id' => $line->docligne_id,
                        'company_id' => $line->company_id,
                        'company_code' => $line->company_code,
                        'role_id' => null,
                        'next_role_id' => null,
                        'palette_id' => $line->palette_id,
                        'received' => $line->received,
                        'complation_date' => now(),
                        'validated' => true,
                        'status_id' => 11,
                        'first_company_id' => $line->first_company_id,
                    ]);
                }


                $palettes = array_merge($palettes, $line->palettes->pluck('id')->toArray());

                $new_document->companies()->syncWithoutDetaching([
                    $line->company_id => [
                        "status_id"     => 11,
                        "validated_by"  => auth()->id(),
                        "controlled_by" => auth()->id(),
                        "validated_at"  => now(),
                        "controlled_at" => now(),
                    ]
                ]);
            }

            if (!empty($palettes)) {
                Palette::whereIn('id', array_unique($palettes))
                    ->update(['document_id' => $new_document->id]);
            }

            // Achate d'article
            $sellController = new SellController();
            $sellController->calculator($document?->docentete->DO_Piece, $lines->pluck('docligne_id'));



            return response()->json(["message" => "Le document est validé avec succès"]);
        });
    }


    public function updateDocStatus($docentete)
    {
        try {

            $docentete->update(['DO_Statut' => 2]);
        } catch (\Exception $e) {
            throw $e;
        }
    }




    public function validate(Request $request, $piece)
    {
        if (!$request->user()->hasRole('preparation')) {
            return response()->json(["message" => "L'utilisateur n'est pas autorisé"], 401);
        }

        $document = Document::where('piece', $piece)
            ->orWhere('piece_bl', $piece)
            ->first();

        if (!$document) {
            Log::warning('Document not found', [
                'piece' => $piece,
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                "message" => "Le document n'existe pas"
            ], 404);
        }

        try {
            DB::transaction(function () use ($document) {

                foreach ($document->lines->where('company_id', auth()->user()->company_id) as $line) {
                    $line->update(['status_id' => 11]);
                }

                $allLinesValidated = $document->lines
                    ->every(fn($line) => $line->status_id == 11);

                if ($allLinesValidated) {
                    $document->update([
                        'status_id' => 11,
                        'validated_by' => auth()->id()
                    ]);

                    $this->updateDocStatus($document?->docentete);
                }

                $document->companies()->updateExistingPivot(
                    auth()->user()->company_id,
                    [
                        'status_id' => 11,
                        'validated_by' => auth()->id(),
                        'validated_at' => now()
                    ]
                );


                $document->companies()->syncWithoutDetaching([
                    auth()->user()->company_id => [
                        'validated_by' => auth()->id(),
                        'validated_at' => now()
                    ],
                ]);

                // Achat d'article
                $sellController = new SellController();
                $sellController->calculator(
                    $document?->docentete->DO_Piece,
                    $document->lines
                        ->where('company_id', auth()->user()->company_id)
                        ->pluck('docligne_id')
                );
            });

            return response()->json([
                "message" => "Le document est validé avec succès"
            ]);
        } catch (\Throwable $e) {

            \Log::error('Document validation failed', [
                'piece' => $piece,
                'document_id' => $document->id ?? null,
                'user_id' => auth()->id(),
                'company_id' => auth()->user()->company_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Une erreur est survenue lors de la validation du document'
            ], 500);
        }
    }


    public function competedPalettes($piece)
    {
        $document = Document::where('piece', $piece)->with('lines.palettes')->first();

        if (!$document) {
            return response()->json(['status' => false, 'message' => 'Document not found'], 404);
        }

        $invalidLines = [];

        foreach ($document->lines as $line) {
            // Sum all quantities from pivot table for this line
            $totalPaletteQuantity = $line->palettes->sum(function ($palette) {
                return $palette->pivot->quantity ?? 0;
            });

            // Compare with required_quantity
            if ($totalPaletteQuantity < floatval($line->docligne->EU_Qte)) {
                $invalidLines[] = [
                    'line_id' => $line->id,
                    'quantity' => floatval($line->docligne->EU_Qte),
                    'total_palette_quantity' => $totalPaletteQuantity
                ];
            }
        }

        if (count($invalidLines)) {
            return response()->json([
                'status' => false,
                'message' => 'Some lines do not meet the required quantity from palettes.',
                'invalid_lines' => $invalidLines
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'All lines have sufficient palette quantities.'
        ]);
    }


    public function show($id)
    {


        $user = auth()->user();
        $userCompanyId = $user->company_id;
        $userRoles = $user->roles()->pluck('name')->toArray();
        $userRoleIds = $user->roles()->pluck('id')->toArray();


        $doc = Document::where('piece', $id)->first();

        $piece = $doc?->lines->first()?->docligne?->DO_Piece ?? $id;


        try {
            $docentete = Docentete::with(['document.status', 'document.companies', 'document.palettes', 'document.shipping'])
                ->select(
                    "DO_Piece",
                    "DO_Ref",
                    "DO_Tiers",
                    "DO_Expedit",
                    "cbMarq",
                    "Type",
                    "DO_Reliquat",
                    "DO_Date",
                    "DO_DateLivr"
                )
                ->where('DO_Piece', $piece)
                ->first();
        } catch (\Throwable $th) {
            $docentete = null;
        }


        $docligneQuery = Docligne::with([
            'article' => function ($query) {
                $query->select("AR_Ref", "Nom", 'Hauteur', 'Largeur', 'Profondeur', 'Longueur', 'Couleur', 'Chant', 'Episseur', 'Description', 'FA_CodeFamille');
            },
            'line.palettes',
            'line.status',
            'line.role',
            'line.roleQuantity',
            'stock' => function ($query) {
                $query->select('code', 'qte_inter', 'qte_serie', 'code_supplier');
            }
        ])
            ->select("DO_Piece", "AR_Ref", 'DL_Design', 'DL_Qte', "Nom", "Hauteur", "Largeur", "Profondeur", "Langeur", "Couleur", "Chant", "Episseur", "cbMarq", "DL_Ligne", 'Description', 'DL_QteBL', 'EU_Qte', 'Line_ID', 'DL_QtePL')
            ->orderBy("DL_Ligne")
            ->where(function ($q) use ($piece) {
                $q->where('DO_Piece', $piece)
                    ->orWhere('DL_PiecePL', $piece);
            });



        // Reliqa rest
        DB::transaction(function () use ($docentete, $docligneQuery) {
            if ($docentete?->DO_Reliquat == "1") {
                foreach ($docligneQuery->get() as $docligne) {
                    $prepared = (float) ($docligne->line->quantity_prepare ?? 0);
                    $delivered = (float) ($docligne->DL_QtePL ?? 0);

                    if ($prepared > 0) {
                        $docligne->update([
                            "DL_QtePL" => max(0, $delivered - $prepared)
                        ]);

                        $line = $docligne->line;
                        $line->update([
                            'quantity_prepare' => 0
                        ]);
                    }
                }
            }
        });


        if (in_array('preparation', $userRoles)) {

            $docligneQuery->whereHas('line', function ($query) use ($userCompanyId) {
                $query->where('company_id', $userCompanyId);
            });
        } elseif (array_intersect(['fabrication', 'montage', 'preparation_cuisine', 'preparation_trailer', 'magasinier', 'peinture'], $userRoles)) {

            $docligneQuery->whereHas('line', function ($query) use ($userCompanyId, $userRoleIds, $id) {

                $query->where('company_id', $userCompanyId)
                    ->where(function ($subQuery) use ($userRoleIds, $id) {

                        $subQuery->whereIn('role_id', $userRoleIds)
                            ->orWhereIn('next_role_id', $userRoleIds);

                        if (auth()->user()->hasRole("fabrication")) {
                            $subQuery->orWhereNotNull('fabricated_by')->orWhereNotNull('cutted_at')->where('piece_pl', $id);
                        }

                        if (auth()->user()->hasRole("peinture")) {
                            $subQuery->orWhereNotNull('peinture_by')->where('piece_pl', $id);
                        }
                    });
            });
        }

        // Execute with chunk processing for large datasets
        $doclignes = $docligneQuery->get();
        return response()->json([
            'docentete' => $docentete,
            'doclignes' => $doclignes
        ], 200);
    }


    public function showTest($id)
    {
        $document = Document::with([
            'lines' => function ($query) {
                $query->with(['palettes', 'docligne'])
                    ->select('id', 'document_id', 'ref', 'name', 'quantity', 'design', 'role_id', 'complation_date', 'status_id', 'company_id');
            }
        ])
            ->where('piece', $id)
            ->select('id', 'piece', 'ref', 'expedition', 'client_id', 'status_id')
            ->first();

        return response()->json($document);
    }



    // Reset Document (Réinitialiser le document)
    public function reset($piece)
    {
        $document = Document::where("piece", $piece)->first();

        if (!$document) {
            return response()->json(['message' => "Document does not exist"], 404);
        }

        foreach ($document->lines as $line) {
            $line->delete();
        }


        if (!auth()->user()->hasRole("commercial")) {
            return response()->json(['message' => "Unauthorized"], 403);
        }

        $document->delete();

        return response()->json(['message' => "Réinitialisé avec succès"], 200);
    }


    private function generateFabricationCode()
    {
        $lastCode = Document::whereNotNull('code')
            ->where('code', 'like', 'BPS%')
            ->orderByDesc('code')
            ->value('code');

        if (!$lastCode) {
            return 'BPS00001';
        }

        $number = (int) substr($lastCode, 3);
        $nextNumber = $number + 1;

        return 'BPS' . str_pad($nextNumber, 5, '0', STR_PAD_LEFT);
    }



    // Transfer to Role (Fabrication, Montage, Preparation)
    public function roleTransfer($request)
    {
        DB::beginTransaction();

        try {
            $request_roles = is_string($request->roles)
                ? explode(',', $request->roles)
                : (array) $request->roles;

            $role = Role::find($request_roles[0] ?? null);
            $next_role = $request_roles[1] ?? null;

            if (!$role) {
                throw new \Exception("Role not found");
            }

            // Map role to status
            $status = match ($role->name) {
                'fabrication' => 3,
                'montage' => 5,
                'peinture' => 6,
                'magasinier',
                'preparation_cuisine',
                'preparation_trailer' => 7,

                // Role 19 = découpe
                // Change 3 if cutting uses another status
                'decoupe' => 3,

                default => throw new \Exception(
                    "Unknown role: {$role->name}"
                ),
            };

            // La fabrication doit obligatoirement avoir un rôle suivant
            if ($role->name === 'fabrication' && !Role::whereKey($next_role)->exists()) {
                throw new \Exception('Veuillez sélectionner le rôle suivant après la fabrication.');
            }

            $lineData = $request->lines;

            $lineIds = [];
            $quantities = [];

            if (is_array($lineData) && !empty($lineData)) {
                if (is_array($lineData[0]) && isset($lineData[0]['line_id'])) {
                    foreach ($lineData as $item) {
                        $lineIds[] = $item['line_id'];
                        $quantities[$item['line_id']] = $item['quantity'] ?? null;
                    }
                } else {
                    $lineIds = $lineData;
                }
            }

            if (empty($lineIds)) {
                throw new \Exception("No lines selected");
            }

            $lineIds = array_unique($lineIds);

            // Lock the rows so two requests can't change them at the same time
            $lines = Line::whereIn('id', $lineIds)->lockForUpdate()->get();

            if ($lines->count() !== count($lineIds)) {
                throw new \Exception('Certaines lignes sont introuvables.');
            }

            if ($lines->map(fn($line) => $line->document?->id)->unique()->count() > 1) {
                throw new \Exception('Les lignes doivent appartenir au même document.');
            }

            $fabricationRoleId = Role::where('name', 'fabrication')->value('id');

            foreach ($lines as $line) {
                if ($line->validated == 1 || $line->complation_date) {
                    throw new \Exception("La ligne {$line->id} est verrouillée.");
                }

                // Don't overwrite a line still in fabrication
                if ($line->role_id == $fabricationRoleId && !auth()->user()->hasRole('preparation')) {
                    throw new \Exception("La ligne {$line->id} est déjà en fabrication.");
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Get document
            |--------------------------------------------------------------------------
            */

            $document = $lines->first()->document;

            if (!$document) {
                throw new \Exception("Document not found");
            }

            /*
            |--------------------------------------------------------------------------
            | Generate fabrication code
            |--------------------------------------------------------------------------
            */

            if (
                $role->name === 'fabrication' &&
                empty($document->code) &&
                intval(auth()->user()->company_id) === 1
            ) {
                $document->code = $this->generateFabricationCode();
            }

            /*
            |--------------------------------------------------------------------------
            | Update document
            |--------------------------------------------------------------------------
            */

            $document->update([
                'status_id' => $status == 7 ? 7 : 2,
                'code' => $document->code,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Update document_companies pivot
            |--------------------------------------------------------------------------
            */

            $pivotData = [
                'status_id' => $status,
                'updated_at' => now(),
            ];

            // If selected role is 19 = cutting
            if ((int) $role->id === 19) {
                $pivotData['cutted_at'] = now();
                $pivotData['cutted_by'] = auth()->id();
            }

            if (auth()->user()->hasRole('preparation')) {
                $pivotData = array_merge($pivotData, [
                    'fabricated_at' => null,
                    'fabricated_by' => null,
                    'cutted_at' => null,
                    'cutted_by' => null,
                    'montage_at' => null,
                    'montage_by' => null,
                    'peinture_at' => null,
                    'peinture_by' => null,
                ]);
            }

            $document->companies()->updateExistingPivot(
                auth()->user()->company_id,
                $pivotData
            );

            /*
            |--------------------------------------------------------------------------
            | Update each line
            |--------------------------------------------------------------------------
            */

            foreach ($lines as $line) {

                $updateData = [
                    'role_id' => $role->id,
                    'status_id' => $status,
                    'next_role_id' => $next_role,
                ];

                if ((int) $role->id === 19) {
                    $updateData['cutted_at'] = now();
                    $updateData['cutted_by'] = auth()->id();
                }

                if (auth()->user()->hasRole('preparation')) {
                    $updateData = array_merge($updateData, [
                        'fabricated_by' => null,
                        'fabricated_at' => null,
                        'mounted_by' => null,
                        'mounted_at' => null,
                        'prepared_by' => null,
                        'prepared_at' => null,
                        'cutted_by' => null,
                        'cutted_at' => null,
                        'montage_at' => null,
                        'montage_by' => null,
                        'peinture_at' => null,
                        'peinture_by' => null,
                    ]);
                }

                $line->update($updateData);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Document transferred successfully',
                'lines' => $lines,
                'quantities' => $quantities ?: null,
            ], 200);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }


    public function generateLineDimensions($docligne)
    {
        $getValue = function ($key) use ($docligne) {
            $value = $docligne->$key ?? 0;
            if ($value > 0) return $value;

            $articleValue = $docligne->article->$key ?? 0;
            return $articleValue > 0 ? $articleValue : 0;
        };

        $width = $getValue('Largeur');
        $height = $getValue('Hauteur');
        $depth = $getValue('Epaisseur');
        $thickness = $getValue('Profondeur');

        // If all values are zero, return empty string
        if ($width + $height + $depth + $thickness == 0) {
            return '';
        }

        // Format cleanly (remove trailing zeros)
        $format = fn($v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

        $width = $format($width);
        $height = $format($height);
        $depth = $format($depth);
        $thickness = $format($thickness);

        return "{$width} x {$height} x {$depth} x {$thickness} mm";
    }





    public function generatePiece(string $type, string $souche): string
    {
        return DB::transaction(function () use ($type, $souche) {
            $result = DB::selectOne(
                "SELECT TOP 1 * 
            FROM F_DOCCURRENTPIECE WITH (UPDLOCK, HOLDLOCK) 
            WHERE DC_IdCol = ? AND DC_Souche = ? AND DC_Domaine = 0",
                [$type, $souche]
            );

            if ($result && preg_match('/^([A-Z0-9]+?)(\d+)$/', $result->DC_Piece, $matches)) {
                $prefix = $matches[1];
                $number = (int)$matches[2];
                $newPiece = $prefix . str_pad($number + 1, strlen($matches[2]), '0', STR_PAD_LEFT);
                $CurrentPiece = $prefix . str_pad($number, strlen($matches[2]), '0', STR_PAD_LEFT);
            } else {
                // No existing row (or unparsable piece) -> build the correct
                // starting reference for THIS type/souche, not a hardcoded one
                $newPiece = $this->buildDefaultPiece($type, $souche);
                $CurrentPiece = $this->buildDefaultPiece($type, $souche);
            }

            DB::statement(
                "MERGE F_DOCCURRENTPIECE WITH (HOLDLOCK) AS target
            USING (SELECT ? AS DC_IdCol, ? AS DC_Souche, 0 AS DC_Domaine) AS src
            ON target.DC_IdCol = src.DC_IdCol 
               AND target.DC_Souche = src.DC_Souche 
               AND target.DC_Domaine = src.DC_Domaine
            WHEN MATCHED THEN
                UPDATE SET DC_Piece = ?
            WHEN NOT MATCHED THEN
                INSERT (DC_IdCol, DC_Souche, DC_Domaine, DC_Piece)
                VALUES (src.DC_IdCol, src.DC_Souche, src.DC_Domaine, ?);",
                [$type, $souche, $newPiece, $newPiece]
            );

            return $CurrentPiece;
        });
    }


    // Transfer to Company controller (Adill)
    public function transferCompany($request)
    {
        DB::beginTransaction();

        try {
            // Get document header with validation
            $docligne = Docligne::with('docentete')->findOrFail($request->lines[0]);
            $docentete = $docligne->docentete ?? throw new \Exception('Document header not found');

            // Get or create document
            $document = Document::where('docentete_id', $docentete->cbMarq)->first();
            $document_piece = Document::where('piece', $docentete->DO_Piece)->first();

            if (!$document && !$document_piece) {
                $piece = str_contains($docentete->DO_Piece, 'BC') ? $this->generatePiece(2, $docentete->DO_Souche) : $docentete->DO_Piece;
                $document = Document::create([
                    'docentete_id' => $docentete->cbMarq,
                    'piece' => $piece,
                    'piece_bc' => $docentete?->DO_Piece,
                    'type' => $docentete->Type,
                    'transfer_by' => auth()->id(),
                    'ref' => $docentete->DO_Ref,
                    'client_id' => $docentete->DO_Tiers,
                    'expedition' => $docentete->DO_Expedit,
                    'urgent' => $request->urgent ?? 0,
                    'created_at' => now(),
                    'status_id' => 1,
                    'delivery_date' => $docentete?->DO_DateLivr
                ]);
            }

            // Attach company if needed
            $document->companies()->syncWithoutDetaching([
                $request->company => [
                    'status_id' => 1,
                    'updated_at' => now(),
                    'printed' => false,
                    'created_at' => now(),


                ]
            ]);

            // Load all lines and articles efficiently
            $doclignes = Docligne::with('article')->whereIn('cbMarq', $request->lines)->get();
            $articles = ArticleStock::whereIn('code', $doclignes->pluck('AR_Ref')->filter())->get()->keyBy('code');

            // Process lines
            foreach ($doclignes as $line) {
                $line->update(['DL_QteBL' => 0]);

                if (! $line->AR_Ref) {
                    continue;
                }

                $article = $articles->get($line->AR_Ref);

                if ($request->urgent) {
                    $availableStock = $this->stockService->calculateStock(
                        $line->AR_Ref,
                        $document->company_id
                    );

                    if ($availableStock < (int) $line->EU_Qte) {
                        return response()->json([
                            'message' => "L’article {$line->AR_Ref} ne dispose pas d’un stock suffisant. Quantité disponible : {$availableStock}"
                        ], 422);
                    }
                }

                $new_line = Line::firstOrCreate(
                    ['docligne_id' => $line->cbMarq],
                    [
                        'tiers' => $line->CT_Num,
                        'name' => $line->Nom ?: trim(implode(' ', array_filter([
                            $line->article?->Nom,
                            $line->article?->Couleur,
                            $line->Description
                        ]))),
                        'ref' => $line->AR_Ref,
                        'design' => $line->DL_Design,
                        'quantity' => $line->EU_Qte,
                        'dimensions' => $this->generateLineDimensions($line),
                        'company_id' => $request->company,
                        'first_company_id' => $request->company,
                        'document_id' => $document->id,
                        'company_code' => $article?->company_code,
                        'piece_bc' => $docentete->DO_Piece,
                        'piece_pl' => $document->piece,
                        'status_id' => 1,
                    ]
                );

                $line->update([
                    'Line_ID' => $new_line->id
                ]);
            }

            // Update piece only if document was just created AND DO_Piece contains 'BC'
            if ($document->wasRecentlyCreated && str_contains($docentete->DO_Piece, 'BC')) {
                DB::statement('EXEC Update_DO_Piece ?, ?, ?', [$docentete->DO_Piece, $document->piece, 2]);
            }

            if ($request->urgent) {
                $new_docentete = Docentete::where('DO_Piece', $document->piece)->first();
                foreach ($new_docentete->doclignes as $docligne) {
                    $docligne->update([
                        "DL_QteBL" => $docligne->DL_Qte,
                        'Line_ID' => $line->id
                    ]);
                }

                $sellController = new SellController();
                $sellController->calculator($new_docentete->DO_Piece);

                $new_docentete->update([
                    'DO_Statut' => 2
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'piece' => $document->piece,
                'message' => 'Document transféré avec succès',
            ]);
        } catch (\Exception $e) {
            \Log::error($e);
            DB::rollBack();
            if (str_contains($e->getMessage(), "Cet élément est en cours d'utilisation")) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Ce document est actuellement ouvert dans Sage. Fermez-le et réessayez."
                ], 409);
            }

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }


    // Transfer funciton controller
    public function transfer(Request $request)
    {

        try {
            $user = auth()->user();

            if ($user->hasRole("commercial")) {

                $validator = Validator::make($request->all(), [
                    'company' => 'required|integer|exists:companies,id',
                    'lines' => 'required|array'
                ]);

                if ($validator->fails()) {
                    return response()->json([
                        'errors' => $validator->errors(),
                        'message' => $validator->errors()->first()
                    ], 422);
                }

                return $this->transferCompany($request);
            } else {

                $validator = Validator::make($request->all(), [
                    'roles' => 'required',
                    'lines' => 'required|array'
                ]);

                if ($validator->fails()) {
                    return response()->json([
                        'errors' => $validator->errors(),
                        'message' => $validator->errors()->first()
                    ], 422);
                }

                return $this->roleTransfer($request);
            }
        } catch (\Illuminate\Database\QueryException $e) {

            if (str_contains($e->getMessage(), "Cet élément est en cours d'utilisation")) {

                return response()->json([
                    'status' => 'error',
                    'message' => "Ce document est actuellement ouvert dans Sage. Fermez-le et réessayez."
                ], 409);
            }

            throw $e;
        }
    }




    // Document list with pregress
    public function progress($piece)
    {
        $document = Document::with(['docentete.doclignes', 'lines.palettes'])->where("piece", $piece)->first();

        if (!$document) {
            return response()->json(["message" => "Document not found"], 404);
        }

        $required_qte = $document->lines->sum("quantity") ?? 0;

        $current_qte = 0;
        foreach ($document->lines as $line) {
            foreach ($line->palettes as $palette) {
                $current_qte += $palette->pivot->quantity;
            }
        }

        $progress = $required_qte > 0 ? round(($current_qte / $required_qte) * 100, 2) : 0;

        return response()->json([
            'current_qte' => $current_qte,
            'required_qte' => $required_qte,
            'progress' => intval($progress)
        ]);
    }



    //
    public function fabrication(Request $request)
    {

        $user_roles = auth()->user()->roles()->pluck('name', 'id');

        if ($user_roles->isEmpty()) {
            return response()->json([]);
        }

        $documents = Document::whereHas("lines", function ($query) use ($user_roles) {
            $query->where("company_id", auth()->user()->company_id);

            $common = array_intersect($user_roles->toArray(), ['fabrication', 'montage']);
            if (!empty($common)) {
                $query->whereIn("role_id", $user_roles->keys());
            }
        });

        $query = Docentete::query()
            ->select([
                'DO_Reliquat',
                'DO_Piece',
                'DO_Ref',
                'DO_Tiers',
                'cbMarq',
                \DB::raw("CONVERT(VARCHAR(10), DO_Date, 111) AS DO_Date"),
                \DB::raw("CONVERT(VARCHAR(10), DO_DateLivr, 111) AS DO_DateLivr"),
                'DO_Expedit'
            ])
            ->whereIn("DO_Piece", $documents->pluck('piece'))
            ->orderByDesc("DO_Date")
            ->where('DO_Domaine', 0)
            ->where('DO_Statut', 1);


        if ($request->has('status')) {
            $query->where('DO_Type', $request->type);
        } else {
            $query->where('DO_Type', 1);
        }

        if ($request->has('search') && $request->search !== '') {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('DO_Reliquat', 'like', "%$search%")
                    ->orWhere('DO_Piece', 'like', "%$search%")
                    ->orWhere('DO_Ref', 'like', "%$search%")
                    ->orWhere('DO_Tiers', 'like', "%$search%");
            });
        }


        $results = $query->paginate(20);

        return response()->json($results);
    }



    // Expidition List document
    public function shipping(Request $request)
    {
        $documents = Document::with('docentete')
            ->whereHas('docentete', function ($query) {
                $query->where('DO_Domaine', 0)
                    ->where('DO_Type', 3);
            })
            ->orderByDesc('created_at')
            ->get();

        return response()->json($documents);
    }



    /**
     * Builds the correct starting piece reference for a given type/souche
     * when no row exists yet in F_DOCCURRENTPIECE.
     *
     * DC_Souche = 0 -> no "B" prefix (e.g. PL, BC, BL, FA...)
     * DC_Souche = 1 -> "B" prefix   (e.g. BPL, BBC, BBL, BFA...)
     */
    private function buildDefaultPiece(string $type, string $souche): string
    {
        // DC_IdCol => document code, based on your existing data
        $codeMap = [
            '0' => 'DE',
            '1' => 'BC',
            '2' => 'PL',
            '3' => 'BL',
            '4' => 'BR',
            '5' => 'BV',
            '6' => 'FA',
            '7' => 'FR',
            '8' => 'FV',
        ];

        if (!isset($codeMap[$type])) {
            throw new \InvalidArgumentException("Unknown document type: {$type}");
        }

        $code    = $codeMap[$type];
        $bPrefix = ((string)$souche === '1') ? 'B' : '';
        $year    = date('y'); // "26" for 2026, adjust if your system doesn't rotate by year

        return $year . $bPrefix . $code . '000001';
    }


    public function generatePieceDuplication($piece, $souche): string
    {
        return DB::transaction(function () use ($souche, $piece) {
            $cbMarq = null;
            if (intval($souche) == 1) {
                if (str_contains($piece, 'FA')) {
                    $cbMarq = null; // BFA
                } elseif (str_contains($piece, 'BL')) {
                    $cbMarq = 13; // BBL
                } elseif (str_contains($piece, 'PL')) {
                    $cbMarq = 12; // BBL
                }
            } elseif (intval($souche) == 0) {
                if (str_contains($piece, 'BFA')) {
                    $cbMarq = null; // FA
                } elseif (str_contains($piece, 'BBL')) {
                    $cbMarq = 4; // BL
                } elseif (str_contains($piece, 'BPL')) {
                    $cbMarq = 3; // PL
                }
            }
            if (!$cbMarq) {
                throw new \Exception("Impossible de modifier ce document '$piece' and et '$souche'");
            }
            $result = DB::selectOne("SELECT TOP 1 * FROM F_DOCCURRENTPIECE WHERE cbMarq = ?", [$cbMarq]);
            $currentPiece = $result?->DC_Piece ?? '26FA000000';
            if (preg_match('/^([A-Z0-9]+?)(\d+)$/', $currentPiece, $matches)) {
                $prefix = $matches[1];
                $number = (int)$matches[2];
                $nextNumber = $number + 1;
                $newPiece = $prefix . str_pad($nextNumber, strlen($matches[2]), '0', STR_PAD_LEFT);
            } else {
                $newPiece = '26FA000001';
            }
            DB::update("UPDATE F_DOCCURRENTPIECE SET DC_Piece = ? WHERE cbMarq = ?", [$newPiece, $cbMarq]);
            return $currentPiece;
        });
    }




    public function duplicate($piece, Request $request)
    {
        try {
            $souche = $request->souche === 'Souche A' ? 0 : 1;

            $docentete = Docentete::where('DO_Piece', $piece)->firstOrFail();

            if ($souche == intval($docentete->DO_Souche)) {
                $soucheName = $souche == 0 ? "Souche A" : "Souche B";
                return response()->json([
                    'status' => 'error',
                    'message' => "Ce document est déjà dans la $soucheName"
                ], 400);
            }

            $client = Compte::where('CT_Num', $request->client)->exists();

            if (!$client && !empty($request->client)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Le client n'existe pas : {$request->client}"
                ], 400);
            }



            $new_piece = $this->generatePieceDuplication($piece, $souche);

            $docentete->update([
                'DO_Piece'  => $new_piece,
                'DO_Tiers'  => $request->client ?? $docentete->DO_Tiers,
                'DO_Souche' => $souche
            ]);


            Docligne::where("DO_Piece", $piece)->update([
                'DO_Piece' => $new_piece
            ]);

            DB::table('F_DOCREGL')
                ->where('DO_Piece', $piece)
                ->update([
                    'DO_Piece' => $new_piece
                ]);

            // Update F_REGLECH
            DB::table('F_REGLECH')
                ->where('DO_Piece', $piece)
                ->update([
                    'DO_Piece' => $new_piece
                ]);

            return response()->json([
                'status' => 'success',
                'message' => $new_piece,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), "Cet élément est en cours d'utilisation")) {

                return response()->json([
                    'status' => 'error',
                    'message' => "Ce document est actuellement ouvert ou utilisé dans Sage. 
                               Fermez-le et réessayez."
                ], 409);
            }

            throw $e;
        }
    }





    public function change($piece)
    {
        $docentete = Docentete::findOrFail($piece);

        $docentete->update([
            'DO_Tiers'  => 'CL150',
            'DO_Souche' => '0',
        ]);

        foreach ($docentete->doclignes as $docligne) {
            $docligne->update([
                'CT_Num' => 'CL150',
            ]);
        }

        return response()->json(['success' => true]);
    }


    public function delete($piece = '26FA002095', $type = 6)
    {
        try {
            // Execute the stored procedure
            DB::statement("EXEC sp_DeleteDocument @DO_Piece = ?, @DO_Type = ?", [$piece, $type]);

            return response()->json([
                'success' => true,
                'message' => "Suppression terminée pour le document $piece."
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), '82176')) {
                \Log::info("Trigger warning 82176 ignored during deletion of $piece");
                return response()->json([
                    'success' => true,
                    'message' => "Suppression terminée (trigger warning 82176 ignoré) pour le document $piece."
                ]);
            }


            \Log::error('Erreur suppression document: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => "Erreur lors de la suppression du document $piece.",
                'error' => $e->getMessage()
            ], 500);
        }
    }



    public function fullValidation(Request $request)
    {
        // Allow only super admin
        if (!Auth::user() || !Auth::user()->hasRole('super_admin')) {
            return response()->json([
                'message' => 'Unauthorized'
            ], 403);
        }

        // Validation
        $validator = Validator::make($request->all(), [
            'piece' => 'required|string|min:4|max:15',
        ]);

        if ($validator->fails()) {
            return response()->json([
                "message" => $validator->messages()->first(),
                'error' => $validator->messages()
            ], 422);
        }

        $piece = $request->piece;

        $new_docentete = Docentete::where('DO_Piece', $piece)->first();

        if (!$new_docentete) {
            return response()->json([
                'message' => 'Document not found'
            ], 404);
        }

        foreach ($new_docentete->doclignes as $docligne) {
            $docligne->update([
                "DL_QteBL" => $docligne->DL_Qte,
            ]);


            if ($docligne?->line) {
                $docligne?->line->update([
                    'status_id' => 11,
                ]);
            }
        }

        $document = Document::where('piece', $piece)?->first();

        if ($document) {
            $document?->update([
                'status_id' => 11
            ]);

            foreach ($document?->companies as $company) {
                $company?->update([
                    'status_id' => 11
                ]);
            }
        }

        app(SellController::class)->calculator($new_docentete->DO_Piece);

        $new_docentete->update([
            'DO_Statut' => 2
        ]);

        return response()->json([
            'message' => 'Validation réussie'
        ]);
    }



    public function notTransferred()
    {

        $docentetes = Docentete::whereHas('doclignes', function ($query) {
            $query->whereNull('Line_ID');
        })->limit(10)->get();
        // return $docentetes;

        return response()->json($docentetes, 200, [], JSON_INVALID_UTF8_IGNORE);
    }
}
