</div>
</div>
<script>
(function () {
    document.getElementById('sidebarToggle')?.addEventListener('click', () => {
        document.getElementById('adminSidebar')?.classList.toggle('collapsed');
        document.getElementById('adminMain')?.classList.toggle('collapsed');
    });

    const modal = document.getElementById('eaModal');
    if (!modal) return;
    const form = modal.querySelector('form');
    const title = modal.querySelector('.modal-title');
    let opener = null;

    function open(data) {
        form.reset();
        form.querySelectorAll('[data-locked]').forEach(el => { el.readOnly = !!(data && data.source_table); });
        form.querySelectorAll('[data-locked-note]').forEach(el => { el.hidden = !(data && data.source_table); });
        form.elements.id.value = '';
        Object.entries(data || {}).forEach(([key, value]) => {
            const el = form.elements.namedItem(key);
            if (el && 'value' in el && el.type !== 'file') el.value = value === null ? '' : value;
        });
        title.textContent = (data ? 'Edit ' : 'Add ') + modal.dataset.noun;
        modal.classList.add('open');
        form.querySelector('input:not([type=hidden]), select')?.focus();
    }
    function close() {
        modal.classList.remove('open');
        opener?.focus();
    }

    document.addEventListener('click', e => {
        const button = e.target.closest('[data-ea-add], [data-ea-edit]');
        if (button) {
            opener = button;
            open(button.dataset.eaEdit ? JSON.parse(button.dataset.eaEdit) : null);
        } else if (e.target === modal || e.target.closest('[data-ea-close]')) {
            close();
        }
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('open')) close(); });
})();
</script>
</body>
</html>
