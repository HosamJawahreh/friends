<aside class="admin-sidebar" aria-label="Admin navigation">
    <div class="admin-sidebar-heading">
        <span class="eyebrow">ADMIN</span>
        <strong>Library control</strong>
    </div>
    <nav class="admin-sidebar-nav">
        <a href="{{ route('admin.library.index') }}" class="{{ request()->routeIs('admin.library.index') ? 'is-active' : '' }}">
            <span aria-hidden="true">01</span>
            <strong>Overview</strong>
        </a>
        <a href="{{ route('admin.library.movies.create', ['tab' => 'collection']) }}" class="{{ request()->routeIs('admin.library.movies.*') ? 'is-active' : '' }}">
            <span aria-hidden="true">02</span>
            <strong>Movies</strong>
        </a>
        <a href="{{ route('admin.library.series.create', ['tab' => 'collection']) }}" class="{{ request()->routeIs('admin.library.series.*') ? 'is-active' : '' }}">
            <span aria-hidden="true">03</span>
            <strong>Series</strong>
        </a>
        <a href="{{ route('admin.library.series.create', ['tab' => 'find']) }}" class="{{ request()->routeIs('admin.library.series.import.*', 'admin.library.series.imports.*') ? 'is-active' : '' }}">
            <span aria-hidden="true">04</span>
            <strong>Imports</strong>
        </a>
        <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'is-active' : '' }}">
            <span aria-hidden="true">05</span>
            <strong>Accounts</strong>
        </a>
        <a href="{{ route('admin.reports.activity.index') }}" class="{{ request()->routeIs('admin.reports.*') ? 'is-active' : '' }}">
            <span aria-hidden="true">06</span>
            <strong>Reports</strong>
        </a>
    </nav>
    <a class="admin-sidebar-back" href="{{ route('home') }}">Back to library <span aria-hidden="true">→</span></a>
</aside>
