@php use App\Domain\Money\Money; @endphp
<section class="card hero {{ $spend->confidence === 'ok' ? 'hero-ok' : 'hero-warn' }}">
    <div class="hero-label">Koliko novca danas smijem potrošiti?</div>
    @if ($spend->confidence === 'ok' && $spend->maxAmountBam !== null)
        <div class="hero-number">{{ Money::format($spend->maxAmountBam) }}</div>
        <div class="hero-sub">uz rezervu {{ Money::format($spend->reserveBam) }} i sve obaveze u planu do {{ \Illuminate\Support\Carbon::parse($spend->today)->addDays($spend->forecast?->horizonDays ?? 91)->format('d.m.Y') }}</div>
    @else
        <div class="hero-number">Nije moguće potvrditi</div>
        <div class="hero-sub">@if ($spend->provisionalAmountBam !== null)Privremena procjena {{ Money::format($spend->provisionalAmountBam) }}, bez potvrde. @endif{{ implode(' ', $spend->missingInputs) }}</div>
    @endif
    <div class="hero-facts">
        @if ($spend->lowestBalance !== null)<span>Najniže raspoloživo: <strong>{{ Money::format($spend->lowestBalance) }}</strong> ({{ \Illuminate\Support\Carbon::parse($spend->lowestDate)->format('d.m.') }})</span>@endif
        @if ($spend->shortfallAmount !== null && Money::cmp($spend->shortfallAmount, '0') > 0)<span class="error">Ispod rezerve za <strong>{{ Money::format($spend->shortfallAmount) }}</strong> od {{ \Illuminate\Support\Carbon::parse($spend->shortfallFirstDate)->format('d.m.') }}</span>@endif
        @if ($spend->negativeFirstDate)<span class="error">Prvi dan u minusu: <strong>{{ \Illuminate\Support\Carbon::parse($spend->negativeFirstDate)->format('d.m.Y') }}</strong></span>@endif
        <span>Scenarij: {{ $spend->scenarioCode }}</span>
    </div>
    <details class="hero-explain"><summary>Kako je izračunato</summary>
        <ol class="small">@foreach ($spend->explanation as $line)<li>{{ $line }}</li>@endforeach</ol>
        @foreach ($spend->warnings as $w)<div class="alert warn small" style="margin:.25rem 0">{{ $w }}</div>@endforeach
    </details>
</section>
