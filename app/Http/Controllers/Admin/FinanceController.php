<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Paiement;
use App\Models\Depense;
use App\Models\Emargement;
use App\Models\Inscription;
use App\Models\Apprenant;
use App\Models\Formation;
use App\Models\GroupeFormation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    public function index()
    {
        $total_revenue = Paiement::sum('montant');
        $total_expenses = Depense::sum('montant');
        $balance = $total_revenue - $total_expenses;
        
        $recent_paiements = Paiement::with(['inscription.apprenant', 'inscription.formation', 'inscription.groupeFormation'])
            ->latest()
            ->take(10)
            ->get();
            
        $recent_depenses = Depense::latest()->take(10)->get();
        
        // Data for charts
        $months = collect(range(5, 0))->map(fn($i) => now()->subMonths($i)->format('M'));
        $revenue_by_month = collect(range(5, 0))->map(fn($i) => 
            Paiement::whereYear('date_paiement', now()->subMonths($i)->year)
                   ->whereMonth('date_paiement', now()->subMonths($i)->month)
                   ->sum('montant')
        );
        $expenses_by_month = collect(range(5, 0))->map(fn($i) => 
            Depense::whereYear('date_depense', now()->subMonths($i)->year)
                   ->whereMonth('date_depense', now()->subMonths($i)->month)
                   ->sum('montant')
        );

        return view('admin.finances.index', compact(
            'total_revenue', 'total_expenses', 'balance', 
            'recent_paiements', 'recent_depenses',
            'months', 'revenue_by_month', 'expenses_by_month'
        ));
    }

    public function payments(Request $request)
    {
        $query = Paiement::with(['inscription.apprenant', 'inscription.formation', 'inscription.groupeFormation']);

        if ($request->filled('groupe_id')) {
            $query->whereHas('inscription', function ($q) use ($request) {
                $q->where('groupe_formation_id', $request->groupe_id);
            });
        }

        if ($request->filled('formation_id')) {
            $query->whereHas('inscription', function ($q) use ($request) {
                $q->where('formation_id', $request->formation_id);
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('recu_numero', 'like', "%{$search}%")
                  ->orWhere('mode_paiement', 'like', "%{$search}%")
                  ->orWhere('reference', 'like', "%{$search}%")
                  ->orWhereHas('inscription.apprenant', function ($q2) use ($search) {
                      $q2->where('prenom', 'like', "%{$search}%")
                         ->orWhere('nom', 'like', "%{$search}%")
                         ->orWhere('matricule', 'like', "%{$search}%");
                  });
            });
        }

        $paiements = $query->latest()->paginate(20)->withQueryString();

        $inscriptions = Inscription::with(['apprenant', 'formation', 'groupeFormation'])
            ->whereNotIn('statut', ['terminee', 'annulee'])
            ->whereHas('formation', function ($q) {
                $q->whereNull('deleted_at');
            })
            ->get()
            ->filter(function ($ins) {
                return $ins->montant_total > $ins->montant_paye;
            })
            ->values();

        $groupes = GroupeFormation::with('formation')
            ->whereHas('formation', function ($q) {
                $q->whereNull('deleted_at');
            })
            ->orderBy('nom')
            ->get();
        $formations = Formation::orderBy('nom')->get();
            
        return view('admin.finances.payments', compact('paiements', 'inscriptions', 'groupes', 'formations'));
    }

    public function storePayment(Request $request)
    {
        $request->validate([
            'inscription_id' => 'required|exists:inscriptions,id',
            'montant' => 'required|numeric|min:0',
            'remise' => 'nullable|numeric|min:0',
            'date_paiement' => 'required|date|before_or_equal:today',
            'mode_paiement' => 'required|string',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $inscription = Inscription::findOrFail($request->inscription_id);
        
        if ($inscription->statut === 'annulee') {
            return redirect()->back()
                ->withInput()
                ->withErrors(['inscription_id' => "Impossible d'enregistrer un paiement pour une inscription annulée."]);
        }

        $reste = $inscription->montant_total - $inscription->montant_paye;
        
        if ($reste <= 0) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Cette inscription est déjà entièrement réglée."]);
        }

        $remise = (float) ($request->remise ?? 0);

        if ($request->montant + $remise <= 0) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Saisissez un montant ou une remise."]);
        }

        if ($request->montant + $remise > $reste) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Le montant saisi et la remise (" . number_format($request->montant + $remise, 0, ',', ' ') . " FCFA) dépassent le reste à payer (" . number_format($reste, 0, ',', ' ') . " FCFA)."]);
        }

        DB::transaction(function () use ($request, $inscription, $remise) {
            $paiement = Paiement::create([
                'inscription_id' => $request->inscription_id,
                'montant' => $request->montant,
                'remise' => $remise,
                'date_paiement' => $request->date_paiement,
                'mode_paiement' => $request->mode_paiement,
                'reference' => $request->reference,
                'recu_numero' => Paiement::generateRecuNumero(),
                'notes' => $request->notes,
                'created_by' => Auth::id(),
            ]);

            // Update inscription paid amount
            $inscription->increment('montant_paye', $request->montant);
            $inscription->ajusterRemise($remise);

            // Automatically transition status from 'en_attente' to 'validee' upon payment
            // (une remise seule ne valide l'inscription que si elle la solde)
            if ($inscription->statut === 'en_attente' && ($request->montant > 0 || $inscription->reste_a_payer <= 0)) {
                $inscription->update(['statut' => 'validee']);
            }
        });

        return redirect()->back()->with('success', 'Paiement enregistré avec succès.');
    }

    public function expenses()
    {
        $depenses = Depense::latest()->paginate(20);
        $categories = Depense::getCategories();
        return view('admin.finances.expenses', compact('depenses', 'categories'));
    }

    public function reliquats(Request $request)
    {
        $paiementDates = Paiement::selectRaw('MIN(date_paiement) as d')->value('d');
        $depenseDates = Depense::selectRaw('MIN(date_depense) as d')->value('d');
        $firstYear = collect([$paiementDates, $depenseDates])->filter()
            ->map(fn ($d) => (int) substr($d, 0, 4))
            ->min() ?? now()->year;
        $years = range(now()->year, min($firstYear, now()->year));

        $year = (int) $request->input('annee', now()->year);
        if (!in_array($year, $years, true)) {
            $year = now()->year;
        }

        $start = "{$year}-01-01";
        $end = "{$year}-12-31";

        // Reliquat reporté des années précédentes
        $report = Paiement::where('date_paiement', '<', $start)->sum('montant')
            - Depense::where('date_depense', '<', $start)->sum('montant');

        $recettesParMois = Paiement::whereBetween('date_paiement', [$start, $end])
            ->get(['date_paiement', 'montant'])
            ->groupBy(fn ($p) => (int) $p->date_paiement->format('n'))
            ->map(fn ($items) => $items->sum('montant'));

        $depensesParMois = Depense::whereBetween('date_depense', [$start, $end])
            ->get(['date_depense', 'montant'])
            ->groupBy(fn ($d) => (int) $d->date_depense->format('n'))
            ->map(fn ($items) => $items->sum('montant'));

        $lastMonth = $year === now()->year ? now()->month : 12;
        $cumul = $report;
        $lignes = collect(range(1, $lastMonth))->map(function ($m) use ($year, $recettesParMois, $depensesParMois, &$cumul) {
            $recettes = (float) ($recettesParMois[$m] ?? 0);
            $depenses = (float) ($depensesParMois[$m] ?? 0);
            $reliquat = $recettes - $depenses;
            $cumul += $reliquat;

            return [
                'mois' => \Carbon\Carbon::create($year, $m, 1)->locale('fr')->translatedFormat('F Y'),
                'recettes' => $recettes,
                'depenses' => $depenses,
                'reliquat' => $reliquat,
                'cumul' => $cumul,
            ];
        })->reverse()->values();

        $totaux = [
            'recettes' => $lignes->sum('recettes'),
            'depenses' => $lignes->sum('depenses'),
            'reliquat' => $lignes->sum('reliquat'),
            'cumul' => $cumul,
        ];

        return view('admin.finances.reliquats', compact('lignes', 'totaux', 'report', 'years', 'year'));
    }

    public function storeExpense(Request $request)
    {
        $request->validate([
            'titre' => 'required|string|max:255',
            'categorie' => ['required', 'string', Rule::in(Depense::getCategories())],
            'montant' => 'required|numeric|min:1',
            'date_depense' => 'required|date|before_or_equal:today',
            'beneficiaire' => 'nullable|string',
            'description' => 'nullable|string',
        ]);

        // Contrôle de caisse : Dépenses espèces ne peuvent pas dépasser le solde de caisse actuel
        if ($request->categorie === 'espèces' || $request->categorie === 'Salaire' || $request->categorie === 'Rémunération Formateur') {
            $total_revenue = Paiement::sum('montant');
            $total_expenses = Depense::sum('montant');
            $balance = $total_revenue - $total_expenses;

            if ($request->montant > $balance) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['montant' => "Le montant de la dépense (" . number_format($request->montant, 0, ',', ' ') . " FCFA) dépasse le solde de caisse général disponible (" . number_format($balance, 0, ',', ' ') . " FCFA)."]);
            }
        }

        Depense::create(array_merge($request->all(), [
            'created_by' => Auth::id()
        ]));

        return redirect()->back()->with('success', 'Dépense enregistrée avec succès.');
    }

    public function receipt(Paiement $paiement)
    {
        $paiement->load(['inscription.apprenant', 'inscription.formation', 'inscription.groupeFormation', 'creator']);
        return view('admin.finances.receipt', compact('paiement'));
    }

    public function updatePayment(Request $request, Paiement $paiement)
    {
        if (!Auth::user()->isSuperAdmin() && !Auth::user()->hasPermission('edit_payment')) {
            abort(403);
        }

        $request->validate([
            'montant' => 'required|numeric|min:0',
            'remise' => 'nullable|numeric|min:0',
            'date_paiement' => 'required|date|before_or_equal:today',
            'mode_paiement' => 'required|string',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $inscription = $paiement->inscription;

        if ($inscription->statut === 'annulee') {
            return redirect()->back()
                ->withErrors(['montant' => "Impossible de modifier un paiement pour une inscription annulée."]);
        }

        $other_payments_sum = $inscription->paiements()->where('id', '!=', $paiement->id)->sum('montant');
        $remise = (float) ($request->remise ?? 0);
        $ancienneRemise = (float) $paiement->remise;
        $reste = $inscription->montant_total + $ancienneRemise - $other_payments_sum;

        if ($request->montant + $remise <= 0) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Saisissez un montant ou une remise."]);
        }

        if ($request->montant + $remise > $reste) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Le montant saisi et la remise (" . number_format($request->montant + $remise, 0, ',', ' ') . " FCFA) dépassent le reste à payer (" . number_format($reste, 0, ',', ' ') . " FCFA)."]);
        }

        DB::transaction(function () use ($request, $paiement, $inscription, $remise, $ancienneRemise) {
            // Ajuster le montant payé de l'inscription
            $diff = $request->montant - $paiement->montant;
            $inscription->increment('montant_paye', $diff);
            $inscription->ajusterRemise($remise - $ancienneRemise);

            // Mettre à jour le paiement
            $paiement->update([
                'montant' => $request->montant,
                'remise' => $remise,
                'date_paiement' => $request->date_paiement,
                'mode_paiement' => $request->mode_paiement,
                'reference' => $request->reference,
                'notes' => $request->notes,
            ]);
        });

        return redirect()->back()->with('success', 'Paiement modifié avec succès.');
    }

    public function destroyPayment(Paiement $paiement)
    {
        if (!Auth::user()->isSuperAdmin() && !Auth::user()->hasPermission('delete_payment')) {
            abort(403);
        }

        DB::transaction(function () use ($paiement) {
            $inscription = $paiement->inscription;
            
            // Déduire le montant du paiement de l'inscription
            $inscription->decrement('montant_paye', $paiement->montant);
            $inscription->ajusterRemise(-(float) $paiement->remise);

            // Supprimer le paiement
            $paiement->delete();
        });

        return redirect()->back()->with('success', 'Paiement supprimé avec succès.');
    }

    public function trainerPayments()
    {
        // Charger les groupes qui ont des formateurs et charger avec inscriptions.paiements et inscriptions.formation
        $groupesFormation = GroupeFormation::with(['formation', 'formateurs', 'inscriptions.paiements', 'inscriptions.formation', 'emargements'])
            ->whereHas('formateurs')
            ->get();
            
        // Charger les paiements de commission formateurs
        $payments = Depense::with(['formation', 'groupeFormation', 'trainer'])
            ->where('categorie', 'Rémunération Formateur')
            ->latest()
            ->paginate(20);
            
        // Construire les données JSON préchargées pour le JS
        $formationsData = $groupesFormation->map(function($groupe) {
            // Calculer le total collecté uniquement sur les frais de formation (exclure les frais d'inscription)
            $total_collecte_formation = $groupe->inscriptions->sum(function($ins) {
                $frais_insc = $ins->formation->frais_inscription ?? 0;
                $cout_formation = $ins->formation->cout ?? 0;
                return min($cout_formation, max(0, $ins->montant_paye - $frais_insc));
            });
            
            // Calculer le total des contrats uniquement sur les frais de formation
            $total_contrats_formation = $groupe->inscriptions->sum(function($ins) {
                return max(0, ($ins->formation->cout ?? 0) - $ins->montant_remise);
            });
            
            $formateurs = $groupe->formateurs->map(function($trainer) use ($groupe, $total_collecte_formation, $total_contrats_formation) {
                $commissionType = $trainer->pivot->commission_type ?? 'pourcentage';
                $percentage = $trainer->pivot->taux_commission ?? 0;
                $fixedAmount = (float) ($trainer->pivot->montant_commission ?? 0);
                
                if ($commissionType === 'montant') {
                    $commission_contrat = $fixedAmount;
                    $commission_acquise = $fixedAmount;
                } else {
                    // Commission sur les contrats inscrits (seulement frais de formation)
                    $commission_contrat = ($total_contrats_formation * $percentage) / 100;

                    // Commission sur l'argent réellement collecté (seulement frais de formation)
                    $commission_acquise = ($total_collecte_formation * $percentage) / 100;
                }
                
                // Déjà payé à ce formateur pour ce groupe
                $deja_paye = Depense::where('user_id', $trainer->id)
                    ->where('groupe_formation_id', $groupe->id)
                    ->where('categorie', 'Rémunération Formateur')
                    ->sum('montant');
                    
                $reste_a_payer = $commission_acquise - $deja_paye;
                $heures_prevues = $groupe->heures_prevues;
                $minutes_validees = $groupe->emargements
                    ->where('formateur_id', $trainer->id)
                    ->where('statut', Emargement::STATUT_VALIDE)
                    ->sum('duree_minutes');
                $heures_validees = round($minutes_validees / 60, 2);
                
                return [
                    'id' => $trainer->id,
                    'name' => $trainer->name,
                    'email' => $trainer->email,
                    'phone' => $trainer->phone,
                    'commission_type' => $commissionType,
                    'percentage' => $percentage,
                    'fixed_amount' => $fixedAmount,
                    'commission_contrat' => $commission_contrat,
                    'commission_acquise' => $commission_acquise,
                    'deja_paye' => $deja_paye,
                    'reste_a_payer' => max(0, $reste_a_payer),
                    'heures_prevues' => $heures_prevues,
                    'heures_validees' => $heures_validees,
                    'heures_manquantes' => max(0, round($heures_prevues - $heures_validees, 2)),
                    'suivi_complet' => $heures_prevues <= 0 || $heures_validees >= $heures_prevues,
                ];
            });
            
            return [
                'id' => $groupe->id,
                'nom' => $groupe->nom,
                'code' => $groupe->code,
                'formation_nom' => $groupe->formation->nom ?? '',
                'total_collecte' => $total_collecte_formation,
                'total_contrats' => $total_contrats_formation,
                'formateurs' => $formateurs
            ];
        });

        return view('admin.finances.trainer_payments', compact('payments', 'formationsData', 'groupesFormation'));
    }

    public function storeTrainerPayment(Request $request)
    {
        $request->validate([
            'groupe_formation_id' => 'required|exists:groupes_formation,id',
            'user_id' => 'required|exists:users,id',
            'montant' => 'required|numeric|min:1',
            'date_paiement' => 'required|date|before_or_equal:today',
            'mode_paiement' => 'required|string',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
            'montant_retranchement' => 'nullable|numeric|min:0',
            'motif_retranchement' => 'nullable|string|max:1000',
        ]);
        
        $groupeFormation = GroupeFormation::with(['formation', 'formateurs' => function($q) use ($request) {
            $q->where('users.id', $request->user_id);
        }, 'inscriptions.paiements', 'inscriptions.formation'])->findOrFail($request->groupe_formation_id);
        
        $trainer = $groupeFormation->formateurs->first();
        if (!$trainer) {
            return redirect()->back()->withErrors(['user_id' => 'Le formateur sélectionné n\'est pas associé à ce groupe.']);
        }
        
        // Calculer le total collecté uniquement sur les frais de formation (exclure les frais d'inscription)
        $total_collecte_formation = $groupeFormation->inscriptions->sum(function($ins) {
            $frais_insc = $ins->formation->frais_inscription ?? 0;
            $cout_formation = $ins->formation->cout ?? 0;
            return min($cout_formation, max(0, $ins->montant_paye - $frais_insc));
        });
        
        $commissionType = $trainer->pivot->commission_type ?? 'pourcentage';
        $percentage = $trainer->pivot->taux_commission ?? 0;
        $fixedAmount = (float) ($trainer->pivot->montant_commission ?? 0);
        $commission_acquise = $commissionType === 'montant'
            ? $fixedAmount
            : ($total_collecte_formation * $percentage) / 100;
        
        $deja_paye = Depense::where('user_id', $request->user_id)
            ->where('groupe_formation_id', $request->groupe_formation_id)
            ->where('categorie', 'Rémunération Formateur')
            ->sum('montant');
            
        $reste = $commission_acquise - $deja_paye;
        
        if ($reste <= 0) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Ce formateur a déjà perçu la totalité de sa commission acquise."]);
        }
        
        $heuresPrevues = $groupeFormation->heures_prevues;
        $minutesValidees = Emargement::where('groupe_formation_id', $groupeFormation->id)
            ->where('formateur_id', $trainer->id)
            ->where('statut', Emargement::STATUT_VALIDE)
            ->get()
            ->sum('duree_minutes');
        $heuresValidees = round($minutesValidees / 60, 2);
        $suiviComplet = $heuresPrevues <= 0 || $heuresValidees >= $heuresPrevues;
        $retranchement = $suiviComplet ? 0 : (float) ($request->montant_retranchement ?? 0);
        $resteApresRetranchement = max(0, $reste - $retranchement);

        if (!$suiviComplet && !$request->has('montant_retranchement')) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant_retranchement' => "Le retranchement doit être renseigné car le volume horaire validé est incomplet."]);
        }

        if (!$suiviComplet && $retranchement > 0 && !$request->filled('motif_retranchement')) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['motif_retranchement' => "Le motif du retranchement est obligatoire."]);
        }

        if ($retranchement > $reste) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant_retranchement' => "Le retranchement ne peut pas dépasser le solde de commission restant."]);
        }

        if ($request->montant > $resteApresRetranchement) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['montant' => "Le montant final (" . number_format($request->montant, 0, ',', ' ') . " FCFA) dépasse le solde autorisé après retranchement (" . number_format($resteApresRetranchement, 0, ',', ' ') . " FCFA)."]);
        }
        
        // Contrôle de caisse
        if ($request->mode_paiement === 'espèces') {
            $total_revenue = Paiement::sum('montant');
            $total_expenses = Depense::sum('montant');
            $balance = $total_revenue - $total_expenses;
            
            if ($request->montant > $balance) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['montant' => "Le montant du versement en espèces (" . number_format($request->montant, 0, ',', ' ') . " FCFA) dépasse le solde de caisse disponible (" . number_format($balance, 0, ',', ' ') . " FCFA)."]);
            }
        }
        
        $description = ($commissionType === 'montant'
            ? "Commission fixe de " . number_format($fixedAmount, 0, ',', ' ') . " FCFA sur le groupe " . $groupeFormation->nom
            : "Commission de " . $percentage . "% sur le groupe " . $groupeFormation->nom)
            . ". Suivi pédagogique: " . number_format($heuresValidees, 2, ',', ' ') . " h validées"
            . ($heuresPrevues > 0 ? " sur " . number_format($heuresPrevues, 2, ',', ' ') . " h prévues." : " (volume horaire non défini).");

        if ($retranchement > 0) {
            $description .= " Retranchement de " . number_format($retranchement, 0, ',', ' ') . " FCFA: " . $request->motif_retranchement . ".";
        }

        $description .= " Règlement via " . ucfirst($request->mode_paiement)
            . ($request->reference ? " (Réf: " . $request->reference . ")" : "")
            . ". Notes: " . $request->notes;

        Depense::create([
            'titre' => "Commission Formateur : " . $trainer->name . " - " . $groupeFormation->nom,
            'categorie' => 'Rémunération Formateur',
            'montant' => $request->montant,
            'date_depense' => $request->date_paiement,
            'beneficiaire' => $trainer->name,
            'description' => $description,
            'formation_id' => $groupeFormation->formation_id,
            'groupe_formation_id' => $groupeFormation->id,
            'user_id' => $request->user_id,
            'montant_commission_initial' => $commission_acquise,
            'montant_retranchement' => $retranchement,
            'heures_prevues' => $heuresPrevues,
            'heures_validees' => $heuresValidees,
            'motif_retranchement' => $retranchement > 0 ? $request->motif_retranchement : null,
            'retranchement_defined_by' => Auth::id(),
            'created_by' => Auth::id()
        ]);
        
        return redirect()->back()->with('success', 'Rémunération du formateur enregistrée avec succès.');
    }

    public function trainerReceipt(Depense $depense)
    {
        $depense->load(['formation', 'groupeFormation', 'trainer', 'creator', 'retranchementDefinedBy']);
        return view('admin.finances.trainer_receipt', compact('depense'));
    }

    public function updateExpense(Request $request, Depense $depense)
    {
        if (!Auth::user()->isSuperAdmin() && !Auth::user()->hasPermission('edit_expense')) {
            abort(403);
        }

        $request->validate([
            'titre' => 'required|string|max:255',
            'categorie' => ['required', 'string', Rule::in(Depense::getCategories())],
            'montant' => 'required|numeric|min:1',
            'date_depense' => 'required|date|before_or_equal:today',
            'beneficiaire' => 'nullable|string',
            'description' => 'nullable|string',
        ]);

        if ($request->categorie === 'espèces' || $request->categorie === 'Salaire' || $request->categorie === 'Rémunération Formateur') {
            $total_revenue = Paiement::sum('montant');
            $total_expenses = Depense::where('id', '!=', $depense->id)->sum('montant');
            $balance = $total_revenue - $total_expenses;

            if ($request->montant > $balance) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['montant' => "Le montant de la dépense (" . number_format($request->montant, 0, ',', ' ') . " FCFA) dépasse le solde de caisse général disponible (" . number_format($balance, 0, ',', ' ') . " FCFA)."]);
            }
        }

        $depense->update($request->all());

        return redirect()->back()->with('success', 'Dépense modifiée avec succès.');
    }

    public function destroyExpense(Depense $depense)
    {
        if (!Auth::user()->isSuperAdmin() && !Auth::user()->hasPermission('delete_expense')) {
            abort(403);
        }

        $depense->delete();

        return redirect()->back()->with('success', 'Dépense supprimée avec succès.');
    }

    public function updateTrainerPayment(Request $request, Depense $depense)
    {
        if (!Auth::user()->isSuperAdmin() && !Auth::user()->hasPermission('edit_trainer_payment')) {
            abort(403);
        }

        $request->validate([
            'montant' => 'required|numeric|min:1',
            'date_paiement' => 'required|date|before_or_equal:today',
            'mode_paiement' => 'required|string',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        if (floatval($request->montant) !== floatval($depense->montant)) {
            return redirect()->back()
                ->withErrors(['montant' => "Le montant d'un règlement formateur est automatiquement généré et ne peut pas être modifié."]);
        }

        $total_revenue = Paiement::sum('montant');
        $total_expenses = Depense::where('id', '!=', $depense->id)->sum('montant');
        $balance = $total_revenue - $total_expenses;

        if ($request->montant > $balance) {
            return redirect()->back()
                ->withErrors(['montant' => "Le montant du versement (" . number_format($request->montant, 0, ',', ' ') . " FCFA) dépasse le solde de caisse général disponible (" . number_format($balance, 0, ',', ' ') . " FCFA)."]);
        }

        $trainer = $depense->trainer;
        $groupe = $depense->groupeFormation;
        $formation = $depense->formation;
        $description = "Versement formateur";

        if ($depense->montant_commission_initial !== null) {
            $description .= ". Commission calculée: " . number_format((float) $depense->montant_commission_initial, 0, ',', ' ') . " FCFA";
        }

        if ($formation) {
            $description .= " sur " . $formation->nom;
        }

        if ($groupe) {
            $description .= " / groupe " . $groupe->nom;
        }

        if ($depense->heures_prevues !== null) {
            $description .= ". Suivi pédagogique: " . number_format((float) $depense->heures_validees, 2, ',', ' ') . " h validées"
                . ((float) $depense->heures_prevues > 0 ? " sur " . number_format((float) $depense->heures_prevues, 2, ',', ' ') . " h prévues." : " (volume horaire non défini).");
        }

        if ((float) $depense->montant_retranchement > 0) {
            $description .= " Retranchement de " . number_format((float) $depense->montant_retranchement, 0, ',', ' ')
                . " FCFA: " . $depense->motif_retranchement . ".";
        }

        $description .= " Règlement via " . ucfirst($request->mode_paiement)
            . ($request->reference ? " (Réf: " . $request->reference . ")" : "")
            . ". Notes: " . $request->notes;

        $depense->update([
            'titre' => "Commission Formateur : " . ($trainer->name ?? $depense->beneficiaire) . " - " . ($groupe->nom ?? $formation->nom ?? 'Formation'),
            'montant' => $request->montant,
            'date_depense' => $request->date_paiement,
            'description' => $description,
        ]);

        return redirect()->back()->with('success', 'Versement formateur modifié avec succès.');
    }

    public function destroyTrainerPayment(Depense $depense)
    {
        if (!Auth::user()->isSuperAdmin() && !Auth::user()->hasPermission('delete_trainer_payment')) {
            abort(403);
        }

        $depense->delete();

        return redirect()->back()->with('success', 'Versement formateur supprimé avec succès.');
    }
}
