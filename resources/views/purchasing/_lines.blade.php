{{-- Stavke jedne narudžbe: naručeno, primljeno, u dolasku; unos, fajl, prijem po stavkama i ispravka količine. --}}
@php
    $qty = fn ($v) => \App\Domain\Inventory\Quantity::format($v);
    $closed = in_array($o->status, ['received', 'cancelled'], true);
    $canReceive = $canEdit && ! $closed && $o->lines->isNotEmpty();
    $canAdd = $canEdit && ! $closed && ! $o->receipts->contains(fn ($r) => $r->lines->isEmpty());
@endphp
<tr>
    <td colspan="10">
        <details @if ($o->lines->isNotEmpty() && ! $closed) open @endif>
            <summary class="small">Stavke: {{ $o->lines->isEmpty() ? ($closed ? 'nisu unesene' : 'nisu unesene, roba u dolasku po artiklu nije poznata') : $o->lines->count() }}</summary>
            @if ($o->lines->isNotEmpty())
            <div class="table-wrap"><table>
                <thead><tr><th>Šifra</th><th>Naziv</th><th>Artikal</th><th class="num">Cijena</th><th class="num">Naručeno</th><th class="num">Primljeno</th><th class="num">U dolasku</th>@if ($canReceive)<th>Sada primljeno</th>@endif @if ($canEdit && $o->status !== 'cancelled')<th>Ispravka količine</th>@endif</tr></thead>
                <tbody>@foreach ($o->lines as $l)
                    @php $item = $l->item ?? $l->alias?->item; @endphp
                    <tr>
                        <td class="mono small">{{ $l->code }}</td>
                        <td>{{ $l->name }}</td>
                        <td class="small">@if ($item){{ $item->sku }}@elseif ($l->alias?->status === 'ignored')<span class="muted">zanemareno</span>@else<a class="error" href="{{ route('inventory.index') }}">čeka mapiranje</a>@endif</td>
                        <td class="num">{{ $f($l->unit_price, $o->currency) }}</td>
                        <td class="num">{{ $qty($l->quantity) }}</td>
                        <td class="num">{{ $qty($l->receivedQuantity()) }}</td>
                        <td class="num">{{ $closed ? '—' : $qty($l->outstandingQuantity()) }}</td>
                        @if ($canReceive)<td><input type="text" inputmode="decimal" form="receipt-{{ $o->id }}" name="quantities[{{ $l->id }}]" aria-label="Sada primljeno, {{ $l->code }}" style="width:6rem"></td>@endif
                        @if ($canEdit && $o->status !== 'cancelled')<td>
                            <form method="POST" action="{{ route('purchasing.lines.quantity', $l) }}" class="actions-row">@csrf
                                <input type="text" inputmode="decimal" name="quantity" aria-label="Nova količina, {{ $l->code }}" placeholder="količina" style="width:6rem" required><input type="text" name="reason" aria-label="Razlog ispravke, {{ $l->code }}" placeholder="razlog" style="width:10rem" required><button class="btn small">Ispravi</button>
                            </form></td>@endif
                    </tr>
                @endforeach</tbody>
            </table></div>
            @endif
            @if ($canReceive)
            <form method="POST" action="{{ route('purchasing.receipt', $o) }}" id="receipt-{{ $o->id }}" class="actions-row" style="margin:.5rem 0">@csrf
                <strong class="small">Prijem:</strong>
                <input type="text" name="number" aria-label="Broj prijema" placeholder="broj prijema" style="width:10rem" required><input type="date" name="received_on" aria-label="Datum prijema" value="{{ $today->toDateString() }}" style="width:10rem" required><input type="text" name="total_amount" aria-label="Iznos prijema" placeholder="iznos (prazno = po cijenama)" style="width:14rem"><button class="btn small primary">Evidentiraj prijem</button>
                <span class="small muted">umanjuje robu u dolasku; fizičko stanje raste tek uvozom prijema iz Komorana</span>
            </form>
            @endif
            @if ($canAdd)
            <form method="POST" action="{{ route('purchasing.lines.add', $o) }}" class="actions-row" style="margin:.5rem 0">@csrf
                <strong class="small">Nova stavka:</strong>
                <input type="text" name="item_sku" list="catalog" aria-label="Artikal iz šifarnika" placeholder="naš artikal (SKU)" style="width:11rem"><span class="small muted">ili</span><input type="text" name="code" aria-label="Šifra dobavljača" placeholder="šifra dobavljača" style="width:10rem"><input type="text" name="name" aria-label="Naziv" placeholder="naziv" style="width:12rem"><input type="text" inputmode="decimal" name="quantity" aria-label="Količina" placeholder="količina" style="width:6rem" required><input type="text" inputmode="decimal" name="unit_price" aria-label="Cijena ({{ $o->currency }})" placeholder="cijena ({{ $o->currency }})" style="width:8rem"><button class="btn small">Dodaj</button>
            </form>
            <form method="POST" action="{{ route('purchasing.lines.import', $o) }}" enctype="multipart/form-data" class="actions-row">@csrf
                <strong class="small">Iz fajla:</strong>
                <input type="file" name="file" aria-label="Fajl sa stavkama" accept=".csv,.txt,.xlsx" style="width:auto" required><button class="btn small">Uvezi stavke</button><span class="small muted">CSV ili XLSX s kolonama šifra i količina, po mogućnosti naziv i cijena</span>
            </form>
            @endif
        </details>
    </td>
</tr>
