@php use App\Domain\Access\Permissions as P; @endphp
<nav class="tabs" aria-label="Dobavljači">
    @can(P::DOCUMENTS_VIEW)<a href="{{ route('documents.index') }}" class="{{ request()->routeIs('documents.*') ? 'active' : '' }}">Za provjeru</a>@endcan
    @can(P::INVOICES_VIEW)<a href="{{ route('invoices.index') }}" class="{{ request()->routeIs('invoices.*') ? 'active' : '' }}">Za plaćanje</a>@endcan
</nav>
