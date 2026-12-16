{{-- Dugmad za izvoz trenutno filtrirane tabele. $what je opcioni podskup (npr. plan: events|weeks). --}}
@php $q = array_merge(request()->except(['export', 'page']), isset($what) ? ['what' => $what] : []); @endphp
<span class="export-links small">
    <a href="{{ request()->url().'?'.http_build_query(array_merge($q, ['export' => 'csv'])) }}" title="Izvoz filtriranog u CSV">CSV</a>
    <a href="{{ request()->url().'?'.http_build_query(array_merge($q, ['export' => 'xlsx'])) }}" title="Izvoz filtriranog u Excel">XLSX</a>
</span>
