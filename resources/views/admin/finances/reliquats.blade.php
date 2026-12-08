@extends('layouts.admin')

@section('title', 'Reliquats')

@section('content')
@php
    $fcfa = fn ($v) => number_format($v, 0, ',', ' ') . ' FCFA';
@endphp

<div class="row g-4 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="small text-muted fw-bold text-uppercase mb-1">Recettes reçues {{ $year }}</div>
                <h4 class="fw-bold text-success mb-0">{{ $fcfa($totaux['recettes']) }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="small text-muted fw-bold text-uppercase mb-1">Dépenses {{ $year }}</div>
                <h4 class="fw-bold text-danger mb-0">{{ $fcfa($totaux['depenses']) }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="small text-muted fw-bold text-uppercase mb-1">Reliquat {{ $year }}</div>
                <h4 class="fw-bold mb-0 {{ $totaux['reliquat'] >= 0 ? 'text-primary' : 'text-warning' }}">{{ $fcfa($totaux['reliquat']) }}</h4>
                <div class="small text-muted mt-1">Reliquat cumulé : <strong>{{ $fcfa($totaux['cumul']) }}</strong></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="mb-0 fw-bold"><i class="fas fa-piggy-bank text-primary me-2"></i> Registre des Reliquats (Recettes reçues − Dépenses)</h6>
        <form method="GET" action="{{ route('admin.finances.reliquats') }}" class="d-flex align-items-center gap-2">
            <label for="annee" class="small fw-bold text-muted mb-0">Année</label>
            <select name="annee" id="annee" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                @foreach($years as $y)
                    <option value="{{ $y }}" @selected($y === $year)>{{ $y }}</option>
                @endforeach
            </select>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="bg-light text-uppercase" style="font-size: 0.7rem;">
                <tr>
                    <th class="px-4">Mois</th>
                    <th class="text-end">Recettes reçues</th>
                    <th class="text-end">Dépenses</th>
                    <th class="text-end">Reliquat du mois</th>
                    <th class="text-end px-4">Reliquat cumulé</th>
                </tr>
            </thead>
            <tbody>
                @forelse($lignes as $l)
                    <tr>
                        <td class="px-4 fw-bold text-capitalize">{{ $l['mois'] }}</td>
                        <td class="text-end text-success">{{ $fcfa($l['recettes']) }}</td>
                        <td class="text-end text-danger">{{ $fcfa($l['depenses']) }}</td>
                        <td class="text-end fw-bold {{ $l['reliquat'] >= 0 ? 'text-primary' : 'text-warning' }}">{{ $fcfa($l['reliquat']) }}</td>
                        <td class="text-end px-4 fw-bold">{{ $fcfa($l['cumul']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center py-5 text-muted">Aucune donnée pour cette année</td></tr>
                @endforelse
            </tbody>
            <tfoot class="bg-light">
                @if($report != 0)
                    <tr>
                        <td class="px-4 small text-muted" colspan="4">Reliquat reporté des années précédentes</td>
                        <td class="text-end px-4 small fw-bold">{{ $fcfa($report) }}</td>
                    </tr>
                @endif
                <tr class="fw-bold">
                    <td class="px-4">Total {{ $year }}</td>
                    <td class="text-end text-success">{{ $fcfa($totaux['recettes']) }}</td>
                    <td class="text-end text-danger">{{ $fcfa($totaux['depenses']) }}</td>
                    <td class="text-end {{ $totaux['reliquat'] >= 0 ? 'text-primary' : 'text-warning' }}">{{ $fcfa($totaux['reliquat']) }}</td>
                    <td class="text-end px-4">{{ $fcfa($totaux['cumul']) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
@endsection
