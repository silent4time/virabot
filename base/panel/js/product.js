window.openEditModal = function (p) {
    document.getElementById('edit_enabled').checked = Number(p.vb_enabled) === 1;
    document.getElementById('edit_id').value = p.id || '';
    document.getElementById('edit_name').value = p.name_product || '';
    document.getElementById('edit_price').value = p.price_product || '';
    document.getElementById('edit_volume').value = p.Volume_constraint || '';
    document.getElementById('edit_time').value = p.Service_time || '';
    const category = document.getElementById('edit_cat');
    category.querySelector('[data-legacy]')?.remove();
    if (p.category && !Array.from(category.options).some(o => o.value === p.category)) {
        const option = new Option(p.category + ' (قدیمی)', p.category);
        option.dataset.legacy = '1';
        category.add(option);
    }
    category.value = p.category || '';
    document.getElementById('edit_agent').value = p.agent || '';
    document.getElementById('edit_note').value = p.note || '';

    var sel = document.getElementById('edit_panel');
    if (sel) {
        for (var i = 0; i < sel.options.length; i++) {
            sel.options[i].selected = sel.options[i].value === (p.Location || '');
        }
    }

    openModal('editModal');
};
