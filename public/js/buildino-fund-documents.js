(() => {
    'use strict';
    const form = document.querySelector('[data-fund-document]');
    if (!form) return;
    const unit = form.elements.unit_id, direction = form.elements.direction, target = form.elements.settlement_target;
    const options = Array.from(target.options, option => option.cloneNode(true));
    const update = () => {
        const selected = target.value;
        const enabled = !!unit.value && direction.value === 'receipt';
        target.replaceChildren(...options.filter(option => !option.value || option.dataset.unit === unit.value).map(option => option.cloneNode(true)));
        target.disabled = !enabled;
        target.required = enabled;
        target.value = enabled && Array.from(target.options).some(option => option.value === selected) ? selected : '';
        if (window.jQuery) window.jQuery(target).trigger('change');
    };
    if (window.jQuery) window.jQuery(unit).add(direction).on('change', update);
    else [unit, direction].forEach(field => field.addEventListener('change', update));
    update();
})();
