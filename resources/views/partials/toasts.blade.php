{{-- Alerts of every page, at the top centre over the page: session messages and form errors from the
     server; a page shows its own with window.showToast(text, 'success' | 'error' | 'warning' | 'info').
     Errors stay until closed, the rest go away by themselves. A manual popover: in the top layer, so
     the alerts stay over an open <dialog> too (raised again whenever a dialog opens). --}}
<div id="app-toasts" class="app-toasts" popover="manual" aria-live="polite" data-close-label="{{ __('Закрыть') }}">
    @foreach (['status' => 'success', 'success' => 'success', 'warning' => 'warning', 'error' => 'error'] as $key => $type)
        @if (is_string(session($key)) && session($key) !== '')
            <div class="app-toast {{ $type }}" role="{{ $type === 'error' ? 'alert' : 'status' }}"><p>{{ session($key) }}</p><button type="button" class="app-toast-close" aria-label="{{ __('Закрыть') }}">&times;</button></div>
        @endif
    @endforeach
    @if ($errors->any())
        <div class="app-toast error" role="alert">
            @if (count($errors->all()) === 1)
                <p>{{ $errors->first() }}</p>
            @else
                <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            @endif
            <button type="button" class="app-toast-close" aria-label="{{ __('Закрыть') }}">&times;</button>
        </div>
    @endif
</div>
<script>
(() => {
    const box = document.getElementById('app-toasts');
    const wire = (toast) => {
        toast.querySelector('.app-toast-close')?.addEventListener('click', () => toast.remove());
        if (!toast.classList.contains('error')) setTimeout(() => toast.remove(), 6000);
    };
    window.showToast = (message, type = 'success') => {
        if (!message) return;
        const toast = document.createElement('div');
        toast.className = `app-toast ${['success', 'error', 'warning', 'info'].includes(type) ? type : 'info'}`;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        const text = document.createElement('p');
        text.textContent = message;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'app-toast-close';
        close.setAttribute('aria-label', box.dataset.closeLabel);
        close.textContent = '×';
        toast.append(text, close);
        box.append(toast);
        wire(toast);
    };
    box.querySelectorAll('.app-toast').forEach(wire);
    if (typeof box.showPopover === 'function') {
        const raise = () => {
            if (box.matches(':popover-open')) box.hidePopover();
            box.showPopover();
        };
        raise();
        new MutationObserver((records) => {
            if (records.some((record) => record.target.open)) raise();
        }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open'] });
    }
})();
</script>
