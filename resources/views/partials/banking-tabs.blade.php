<nav class="tabs" aria-label="Banke">
    <a href="{{ route('banking.index') }}" class="{{ request()->routeIs('banking.takings') ? '' : 'active' }}">Računi i izvodi</a>
    <a href="{{ route('banking.takings') }}" class="{{ request()->routeIs('banking.takings') ? 'active' : '' }}">Pazar radnji</a>
</nav>
