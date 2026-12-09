@extends('admin.layout')
@section('title', 'Data sync')

@section('header')
    <h1 class="text-2xl font-bold text-slate-900">Data sync</h1>
    <p class="text-xs text-slate-500 mt-1">How often each client's new and changed records are copied from Odoo into BMS. Only changes are copied, so a run is short. Reports are rebuilt right after a run that found new data.</p>
@endsection

@section('content')
<form method="POST" action="/admin/settings/sync" class="space-y-4 max-w-2xl">
    @csrf
    <div class="panel p-5">
        <h2 class="text-sm font-semibold text-slate-900 mb-3">Frequency</h2>
        <div class="grid sm:grid-cols-3 gap-3">
            @foreach ($intervals as $key => $label)
                <label class="flex items-center gap-2 border rounded-lg p-3 cursor-pointer
                              {{ $interval === $key ? 'border-rose-400 bg-rose-50/50' : 'border-slate-200 hover:border-slate-300' }}">
                    <input type="radio" name="interval" value="{{ $key }}" {{ $interval === $key ? 'checked' : '' }} class="accent-rose-600">
                    <span class="text-sm font-semibold text-slate-900">{{ $label }}</span>
                </label>
            @endforeach
        </div>
        <label class="block mt-4 max-w-xs">
            <span class="text-[11px] font-medium text-slate-600">Time for "Once a day" (Douala time)</span>
            <input name="daily_at" type="time" value="{{ $dailyAt }}" class="mt-1 w-full border border-slate-200 rounded-lg px-3 py-2 text-sm">
        </label>
        <p class="text-[11px] text-slate-500 mt-4">
            Last run started: {{ $lastStart ?? 'not yet under this setting' }}.
            The nightly check for deleted records (02:40) runs whatever is chosen here.
        </p>
    </div>
    <div class="flex justify-end">
        <button class="bg-gradient-to-r from-rose-600 to-orange-600 text-white font-semibold px-4 py-2 rounded-lg text-sm shadow">Save</button>
    </div>
</form>
@endsection
