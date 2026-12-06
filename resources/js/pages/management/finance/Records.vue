<script setup lang="ts">
import { vSelect2 } from '../../../directives/select2';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import UiNumberInput from '../../../components/management/UiNumberInput.vue';
import { itemTotal, today, type InvoiceItem } from '../../../lib/invoice-workspace';
import FinanceFrame from '../../../components/management/FinanceFrame.vue';
import DynamicForm from '../../../components/management/DynamicForm.vue';
import UiConfirmDialog from '../../../components/management/UiConfirmDialog.vue';
import UiRecordCard from '../../../components/management/UiRecordCard.vue';
import { ApiError, apiRequest, rowsFromPayload } from '../../../lib/management-api';
import { readValue, payloadFor } from '../../../lib/building-structure';
import { day, invoiceLabels, money, type InvoiceWorkspace } from '../../../lib/invoice-workspace';
import type { CrudField, CrudRecord, CrudResource } from '../../../types/management';

const props = defineProps<{ resourceKey: string; title: string; resource: CrudResource; workspace: InvoiceWorkspace; csrfToken: string }>();
const root = ref<HTMLElement | null>(null), buildingId = ref(''), search = ref(''), rows = ref<CrudRecord[]>([]);
const listLoaded = ref(false);
const loading = ref(false), busy = ref(false), lookupLoading = ref(false), error = ref(''), success = ref(''), uncertain = ref(false);
const view = ref<'list' | 'detail' | 'editor'>('list'), selected = ref<CrudRecord | null>(null), editing = ref(false), step = ref(0);
const form = ref<CrudRecord>({}), errors = ref<Record<string, string[]>>({}), discard = ref(false), deleting = ref(false);
const page = ref(1), lastPage = ref(1), total = ref(0), operation = ref<NonNullable<CrudResource['actions']>[number] | null>(null);
let ticket = 0, disposed = false, snapshot = '', initializingForm = false;
const inquiryMode = computed(() => props.resourceKey === 'bill-payments' && !operation.value && ['electricity', 'water'].includes(String(form.value.bill_type)));
const inquiry = ref<{ amount: number; details: Record<string, string>; inquiry_token: string } | null>(null);
const inquiring = ref(false);
watch(() => [buildingId.value, form.value.bill_type, form.value.bill_identifier], () => { inquiry.value = null; form.value.inquiry_token = null; }, { flush: 'sync' });
async function inquireBill() {
    if (inquiring.value || busy.value) return;
    inquiring.value = true; error.value = ''; inquiry.value = null;
    const key = JSON.stringify([buildingId.value, form.value.bill_type, form.value.bill_identifier]);
    try {
        const result = await apiRequest<{data: {amount: number; details: Record<string, string>; inquiry_token: string}}>(`/api/v1/buildings/${buildingId.value}/bill-payments/inquiry`, { csrfToken: props.csrfToken, method: 'POST', body: JSON.stringify({bill_type: form.value.bill_type, bill_identifier: form.value.bill_identifier}) });
        if (key !== JSON.stringify([buildingId.value, form.value.bill_type, form.value.bill_identifier])) return;
        inquiry.value = result.data; form.value.amount = result.data.amount; form.value.inquiry_token = result.data.inquiry_token;
    } catch (e) { error.value = e instanceof Error ? e.message : 'استعلام انجام نشد.'; }
    finally { inquiring.value = false; }
}
const expenseMode = computed(() => props.resourceKey === 'expenses' && !operation.value);
const billItems = computed<InvoiceItem[]>({ get: () => (form.value.items || []) as InvoiceItem[], set: value => { form.value.items = value; } });
const billUnits = computed(() => props.workspace.units.filter(unit => String(unit.building_id) === buildingId.value && (!form.value.block_id || String(unit.block_id) === String(form.value.block_id))));
const availablePeriods = computed(() => (props.workspace.periods || []).filter(period => String(period.building_id) === buildingId.value && ['draft', 'calculated'].includes(period.status)));
const categoryMode = computed(() => props.resourceKey === 'expense-categories');
const cardList = computed(() => categoryMode.value || props.resourceKey === 'expenses');
const cardColumns = computed(() => (props.resource.columns || []).filter(column => !['id', 'building_id', 'created_at', 'title', 'status', 'payment_status', 'is_active'].includes(column.key)));
const cardStatus = (row: CrudRecord) => categoryMode.value ? [true, 1, '1'].includes(row.is_active as boolean | number | string) ? 'active' : 'inactive' : String(row.payment_status || row.status || '');
const cardStatusLabel = (row: CrudRecord) => categoryMode.value ? cardStatus(row) === 'active' ? 'فعال' : 'غیرفعال' : format(row.payment_status || row.status, 'status');
const scopeLabel = computed(() => building.value?.title || '');
const categoryParents = ref<{ value: number; label: string; building_id: number | null; abilities?: Record<string, boolean> }[]>(props.workspace.lookups.parent_id || []);
const building = computed(() => props.workspace.buildings.find(row => String(row.id) === buildingId.value));
const allowed = (action: string, row: CrudRecord | null = null) => Boolean(building.value?.abilities[props.workspace.prefix + '.' + action]
    || props.resourceKey === 'expenses' && props.workspace.blocks.some(block => String(block.building_id) === buildingId.value && block.abilities[action] && (!row || String(row.block_id) === String(block.value))));
const expenseBlocks = computed(() => props.workspace.blocks.filter(block => String(block.building_id) === buildingId.value
    && (building.value?.abilities['expenses.create'] || block.abilities.create || editing.value && String(block.value) === String(selected.value?.block_id))));
const automaticExpenseScope = computed(() => props.resourceKey === 'expenses' && !operation.value && expenseBlocks.value.length <= 1);
const expenseScopeLabel = computed(() => expenseBlocks.value.find(block => String(block.value) === String(form.value.block_id))?.label || 'کل ساختمان');
const currency = computed(() => ({ IRR: 'ریال', IRT: 'تومان' }[building.value?.currency || ''] || building.value?.currency || 'واحد پول ساختمان'));
const canCreate = computed(() => Boolean(props.resource.create && allowed('create')));
const filtered = computed(() => rows.value.filter(row => (row.building_id === undefined || String(row.building_id) === buildingId.value) && JSON.stringify(row).toLocaleLowerCase('fa').includes(search.value.trim().toLocaleLowerCase('fa'))));
const billLocked = (row: CrudRecord) => props.resourceKey === 'expenses' && ((row.period_allocations || []) as {charge_period?: {status: string}}[]).some(allocation => !['draft', 'calculated'].includes(allocation.charge_period?.status || ''));
const rowTitle = (row: CrudRecord) => String(row.title || row.account_holder_name || (props.resourceKey === 'loyalty-rules' ? 'قاعده نسخه ' + row.version : props.resourceKey === 'loyalty-claims' ? row.user_name || 'درخواست جایزه' : props.title + ' · ' + row.id));
const labels: Record<string, string> = { ...invoiceLabels, calculated: 'محاسبه‌شده', closed: 'بسته‌شده', calculating: 'در حال محاسبه', paid: 'پرداخت‌شده', unpaid: 'پرداخت‌نشده', approved: 'تأییدشده', rejected: 'ردشده', posted: 'ثبت‌شده', payment_verified: 'تأیید پرداخت', equal: 'مساوی بین واحدها', area: 'بر اساس متراژ', persons: 'بر اساس تعداد ساکنین', owner: 'مالک', resident: 'ساکن / مستأجر', unit: 'کیف پول واحد', electricity: 'برق', gas: 'گاز', water: 'آب', phone: 'تلفن', internet: 'اینترنت', municipality: 'شهرداری', other: 'سایر' };
const fields = computed<CrudField[]>(() => {
    const base = (operation.value ? operation.value.fields || [] : props.resource.fields || []).filter(field => field.name !== 'building_id' && !(inquiryMode.value && ['amount', 'provider', 'payment_identifier'].includes(field.name)) && field.type !== 'json' && !(expenseMode.value && ['amount', 'expense_date', 'block_id'].includes(field.name))).map(field => {
        const result = { ...field };
        if (result.type === 'number') { result.min = result.name === 'amount' || result.name === 'points' || result.name === 'required_points' ? 1 : 0; result.step = 1; if (result.name === 'amount') result.label += ' (' + currency.value + ')'; }
        if (result.type === 'text') result.maxlength = ['reference_number', 'invoice_number', 'bill_identifier', 'payment_identifier', 'provider'].includes(result.name) ? 100 : result.name === 'bank_name' ? 120 : result.name === 'iban' ? 34 : result.name === 'account_number' ? 50 : result.name === 'card_number' ? 19 : 255;
        if (result.type === 'textarea') result.maxlength = result.name === 'reason' ? 2000 : 5000;
        if (props.resourceKey === 'loyalty-rules' && result.name === 'points') result.max = 1000000;
        if (['fund_id', 'financial_category_id', 'building_bank_account_id'].includes(result.name)) result.depends_on = 'building_id';
        const lookup = result.name === 'parent_id' && categoryMode.value ? categoryParents.value : props.workspace.lookups[result.name];
        if (lookup) {
            result.lookup = undefined; result.depends_on = undefined;
            result.options = lookup.filter(row => (!row.building_id || String(row.building_id) === buildingId.value) && (result.name !== 'block_id' || building.value?.abilities['expenses.create'] || row.abilities?.create || editing.value && String(row.value) === String(selected.value?.block_id)));
            if (props.resourceKey === 'expenses' && result.name === 'financial_category_id') result.options = result.options.filter(option => String((option as { parent_id?: number }).parent_id) === String(form.value.category_parent_id));
            if (props.resourceKey === 'expenses' && result.name === 'financial_category_id' && !result.options.length) result.help = 'زیر دسته فعالی برای این دسته وجود ندارد.';
            if (result.name === 'block_id' && !building.value?.abilities['expenses.create'] && (!editing.value || selected.value?.block_id)) { result.required = true; result.help = 'بلوک مجاز برای ثبت هزینه را انتخاب کنید.'; }
            if (result.name === 'building_bank_account_id' && !result.options.length) result.help = 'حساب بانکی فعال و تأییدشده‌ای وجود ندارد. ابتدا در بخش حساب‌های بانکی، حساب را ثبت و تأیید کنید.';
        }
        if (result.name === 'bank_reference') result.required = true;
        if (props.resourceKey === 'incomes' && result.name === 'status') result.default = 'posted';
        return result;
    });
    if (props.resourceKey === 'loyalty-rules' && !operation.value) base.push(...[
        { name: 'amount_step', label: 'مبلغ هر گام امتیاز (' + currency.value + ')', min: 1 },
        { name: 'minimum_amount', label: 'حداقل مبلغ پرداخت (' + currency.value + ')', min: 0 },
        { name: 'maximum_points', label: 'سقف امتیاز هر پرداخت', min: 1 },
        { name: 'expires_days', label: 'اعتبار امتیاز (روز)', min: 1, max: 3650 },
    ].map(field => ({ ...field, type: 'number', step: 1, help: 'اختیاری؛ در صورت خالی‌بودن، مقدار پیش‌فرض سامانه اعمال می‌شود.' })));
    if (expenseMode.value) {
        const categories = (props.workspace.lookups.financial_category_id || []).filter(row => String(row.building_id) === buildingId.value);
        const parents = new Map(categories.map(row => [row.parent_id, { value: row.parent_id!, label: row.parent_title! }]));
        base.splice(Math.max(0, base.findIndex(field => field.name === 'financial_category_id')), 0,
            { name: 'category_parent_id', label: 'دسته اصلی هزینه', type: 'select', required: true, options: (props.workspace.lookups.category_parent_id || [...parents.values()]).filter(row => !('building_id' in row) || !row.building_id || String(row.building_id) === buildingId.value) });
    }
    if (expenseMode.value) {
        base.push({ name: 'start_charge_period_id', label: 'دوره قابل پرداخت', type: 'select', required: true, options: availablePeriods.value.map(period => ({value: period.id, label: period.title})) },
            { name: 'period_installment_count', label: 'تعداد اقساط قابل پرداخت', type: 'select', required: true, default: 1, options: [1,2,3,4,5].map(value => ({value, label: String(value)})) });
    }
    if (expenseMode.value) {
        const order = ['category_parent_id', 'financial_category_id', 'title', 'payer_responsibility', 'invoice_number', 'start_charge_period_id', 'period_installment_count', 'description'];
        for (const field of base) {
            if (field.name === 'invoice_number') field.label = 'شماره رسید / فاکتور';
            if (field.name === 'description') field.label = 'توضیحات هزینه / بدهی';
        }
        return base.filter(field => order.includes(field.name)).sort((a,b) => order.indexOf(a.name) - order.indexOf(b.name));
    }
    return base;
});
const steps = computed(() => categoryMode.value ? ['عنوان دسته هزینه'] : operation.value ? fields.value.length ? ['اطلاعات عملیات', 'بررسی و اجرا'] : ['بررسی و اجرا'] : ['اطلاعات', 'بررسی نهایی']);
const activeFields = computed(() => fields.value.filter(field => !(automaticExpenseScope.value && field.name === 'block_id')));
const billHeadFields = computed(() => fields.value.filter(field => ['category_parent_id', 'financial_category_id', 'title', 'payer_responsibility', 'invoice_number'].includes(field.name)));
const billPeriodFields = computed(() => fields.value.filter(field => ['start_charge_period_id', 'period_installment_count'].includes(field.name)));
const directPerUnit = computed(() => form.value.distribution_mode !== 'equal' && props.workspace.lookups.financial_category_id?.some(category => String(category.value) === String(form.value.financial_category_id) && category.direct_per_unit));
const installmentAmount = computed(() => Math.trunc(Number(form.value.bill_total || 0) / Math.max(1, Number(form.value.period_installment_count || 1))));
const installmentRemainder = computed(() => Number(form.value.bill_total || 0) - installmentAmount.value * Number(form.value.period_installment_count || 1));
const review = computed(() => fields.value.filter(field => form.value[field.name] !== '' && form.value[field.name] !== undefined && form.value[field.name] !== null).map(field => ({ label: field.label, value: field.options?.find(option => String(option.value) === String(form.value[field.name]))?.label ?? format(form.value[field.name], field.name) })));
const format = (value: unknown, key: string): string => {
    if (props.resourceKey === 'expenses' && key === 'block_id' && !value) return 'کل ساختمان';
    if (value === null || value === undefined || value === '') return '—';
    if (key === 'start_charge_period_id') return props.workspace.periods?.find(period => String(period.id) === String(value))?.title || String(value);
    if (key === 'building_id') return building.value?.title || '—';
    const option = props.workspace.lookups[key]?.find(row => String(row.value) === String(value));
    if (option) return option.label;
    if (typeof value === 'boolean') return key === 'is_verified' ? value ? 'تأییدشده' : 'تأییدنشده' : key === 'is_default' ? value ? 'پیش‌فرض' : 'عادی' : value ? 'فعال' : 'غیرفعال';
    if (/(?:_date|_at)$/.test(key)) return day(String(value));
    if (typeof value === 'number' || /amount|points/.test(key)) return money(value);
    if (typeof value === 'object') return String((value as CrudRecord).title || '—');
    return labels[String(value)] || String(value);
};
const visibleActions = (row: CrudRecord) => (props.resource.actions || []).filter(action => {
    if (!building.value?.abilities[props.workspace.actionPermissions[action.key]]) return false;
    if (props.resourceKey === 'bank-accounts') return !row.is_verified;
    if (props.resourceKey === 'loyalty-claims' || props.resourceKey === 'bill-payments') return row.status === 'pending';
    if (props.resourceKey === 'wallet-payouts') return action.key === 'paid' ? row.status === 'approved' : action.key === 'reject' ? ['pending', 'approved'].includes(String(row.status)) : row.status === 'pending';
    return true;
});
const focus = async (selector: string) => { await nextTick(); root.value?.querySelector<HTMLElement>(selector)?.focus(); };
const endpoint = (path: string, row = selected.value) => path.replace(/\{([^}]+)}/g, (_, key: string) => {
    const value = key === 'building_id' ? buildingId.value : row?.[key]; if (value === undefined || value === null || value === '') throw new Error('محدوده عملیات کامل نیست.'); return encodeURIComponent(String(value));
});
const report = (caught: unknown) => {
    errors.value = caught instanceof ApiError ? caught.errors : {};
    const messages = Object.values(errors.value).flat();
    error.value = messages.join('؛ ') || (caught instanceof Error ? caught.message : 'اطلاعات دریافت نشد. دوباره تلاش کنید.');
    void focus('[data-finance-error]');
};
const load = async (target = 1) => {
    listLoaded.value = false; total.value = 0; lastPage.value = 1;
    const version = ++ticket; rows.value = []; error.value = ''; if ((!building.value) || !props.resource.list) { loading.value = false; total.value = 0; lastPage.value = 1; return; }
    loading.value = true;
    try {
        const url = new URL(endpoint(props.resource.list.url), window.location.origin); url.searchParams.set('page', String(target)); url.searchParams.set('per_page', '20'); url.searchParams.set('building_id', buildingId.value);
        if (expenseMode.value) url.searchParams.set('group_by_period', '1');
        const payload = await apiRequest<{ parents?: { id: number; title: string }[]; data: CrudRecord[]; meta?: { current_page: number; last_page: number; total: number }; current_page?: number; last_page?: number; total?: number }>(url.toString(), { csrfToken: props.csrfToken });
        if (disposed || version !== ticket) return;
        listLoaded.value = true;
        if (categoryMode.value) categoryParents.value = (payload.parents || []).map(row => ({ value: row.id, label: row.title, building_id: Number(buildingId.value) }));
        rows.value = rowsFromPayload(payload); page.value = payload.meta?.current_page || payload.current_page || 1; lastPage.value = payload.meta?.last_page || payload.last_page || 1; total.value = payload.meta?.total ?? payload.total ?? rows.value.length;
    } catch (caught) { if (!disposed && version === ticket) report(caught); }
    finally { if (version === ticket) loading.value = false; }
};
const changeBuilding = () => { selected.value = null; search.value = ''; success.value = ''; const url = new URL(window.location.href); buildingId.value ? url.searchParams.set('building_id', buildingId.value) : url.searchParams.delete('building_id'); window.history.replaceState(window.history.state, '', url); void load(); };
const openEditor = async (row: CrudRecord | null = null, action: typeof operation.value = null) => {
    if (busy.value || !building.value) return;
    if (action ? !row || !visibleActions(row).some(item => item.key === action.key) : row ? !allowed('update', row) : !canCreate.value) return;
    selected.value = row; editing.value = Boolean(row && !action); operation.value = action; step.value = 0; error.value = ''; success.value = ''; errors.value = {}; uncertain.value = false;
    initializingForm = true;
    form.value = { building_id: Number(buildingId.value) };
    for (const field of fields.value) form.value[field.name] = action ? field.default ?? (field.type === 'checkbox' ? false : '') : row ? readValue(row, field.name) ?? (row.configuration as CrudRecord | undefined)?.[field.name] ?? field.default ?? (field.type === 'checkbox' ? false : '') : field.default ?? (field.type === 'checkbox' ? false : '');
    if (props.resourceKey === 'expenses' && row) form.value.category_parent_id = props.workspace.lookups.financial_category_id?.find(option => String(option.value) === String(row.financial_category_id))?.parent_id || '';
    if (props.resourceKey === 'expenses' && !action) {
        if (!row && automaticExpenseScope.value) form.value.block_id = expenseBlocks.value[0]?.value ?? '';
        if (row?.payer_responsibility === 'unit') form.value.payer_responsibility = '';
    }
    if (expenseMode.value) {
        form.value.distribution_mode = row?.distribution_mode || 'formula';
        form.value.block_id = row ? row.block_id ?? null : (automaticExpenseScope.value ? expenseBlocks.value[0]?.value ?? null : null);
        form.value.expense_date = row?.expense_date ? String(row.expense_date).slice(0,10) : today();
        form.value.bill_total = row?.amount ?? '';
        form.value.target_unit_ids = row?.target_unit_ids ? [...row.target_unit_ids as number[]] : null;
        form.value.items = row?.items ? JSON.parse(JSON.stringify(row.items)) : [{ title: String(row?.title || ''), quantity: 1, unit_amount: row?.amount || '' }];
    }
    initializingForm = false;
    if (form.value.status === '' && props.resourceKey === 'incomes') form.value.status = 'posted';
    view.value = 'editor'; snapshot = JSON.stringify(form.value); discard.value = false;
    await focus('#finance-record-editor-title');
};
watch(() => form.value.financial_category_id, value => {
    if (initializingForm || props.resourceKey !== 'expenses' || view.value !== 'editor' || operation.value) return;
    const category = props.workspace.lookups.financial_category_id?.find(option => String(option.value) === String(value));
    if (category) { form.value.title = category.label; if (billItems.value.length === 1 && !billItems.value[0].unit_amount) billItems.value[0].title = category.label; }
}, { flush: 'sync' });
watch(() => form.value.category_parent_id, (value, previous) => {
    if (props.resourceKey === 'expenses' && view.value === 'editor' && previous !== undefined && value !== previous) {
        const choice = props.workspace.lookups.financial_category_id?.find(row => String(row.value) === String(form.value.financial_category_id));
        if (String(choice?.parent_id) !== String(value)) form.value.financial_category_id = '';
    }
});
watch(() => form.value.block_id, (value, previous) => { if (expenseMode.value && view.value === 'editor' && value !== previous && !initializingForm) form.value.target_unit_ids = null; }, { flush: 'sync' });
const closeEditor = (force = false) => {
    if (busy.value) return;
    if (!force && JSON.stringify(form.value) !== snapshot) { discard.value = true; return; }
    view.value = selected.value ? 'detail' : 'list'; operation.value = null; discard.value = false; void focus(selected.value ? '#finance-record-detail-title' : '#finance-record-list-title');
};
const validate = (checkFields = fields.value) => {
    const next: Record<string, string[]> = {};
    for (const field of checkFields) {
        const value = form.value[field.name], empty = value === null || value === undefined || typeof value === 'string' && !value.trim();
        if (field.required && empty) next[field.name] = ['این فیلد را تکمیل کنید.'];
        else if (!empty && field.type === 'number' && (!Number.isSafeInteger(Number(value)) || field.min !== undefined && Number(value) < field.min || field.max !== undefined && Number(value) > field.max)) next[field.name] = ['مقدار عددی معتبر وارد کنید.'];
        else if (!empty && field.maxlength && String(value).length > field.maxlength) next[field.name] = ['متن از حداکثر طول مجاز بیشتر است.'];
        else if (!empty && ['date', 'datetime-local'].includes(field.type || '') && !/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2})?$/.test(String(value))) next[field.name] = ['تاریخ یا ساعت معتبر انتخاب کنید.'];
    }
    if (props.resourceKey === 'expenses' && checkFields.some(field => field.name === 'financial_category_id')) {
        const formula = fields.value.find(field => field.name === 'financial_category_id');
        if (!formula?.options?.some(option => String(option.value) === String(form.value.financial_category_id))) {
            next.financial_category_id = ['فرمول فعال همین ساختمان را انتخاب کنید؛ در صورت خالی‌بودن فهرست ابتدا فرمول شارژ را تعریف کنید.'];
        }
    }
    if (form.value.starts_at && form.value.ends_at && String(form.value.ends_at) <= String(form.value.starts_at)) next.ends_at = ['پایان باید بعد از شروع باشد.'];
    if (props.resourceKey === 'bank-accounts' && !operation.value && (String(form.value.iban || '').trim().length < 24 || String(form.value.iban).trim().length > 34)) next.iban = ['شماره شبا باید بین ۲۴ تا ۳۴ نویسه باشد.'];
    if (expenseMode.value) {
        if (!availablePeriods.value.some(period => String(period.id) === String(form.value.start_charge_period_id))) next.start_charge_period_id = ['دوره باز از همین ساختمان انتخاب کنید.'];
        if (Array.isArray(form.value.target_unit_ids) && (!form.value.target_unit_ids.length || form.value.target_unit_ids.some(id => !billUnits.value.some(unit => String(unit.id) === String(id))))) next.target_unit_ids = ['حداقل یک واحد معتبر انتخاب کنید.'];
        if (!billItems.value.length || billItems.value.some(row => !row.title.trim() || !Number.isInteger(Number(row.quantity)) || Number(row.quantity) < 1 || !Number.isSafeInteger(Number(row.unit_amount)) || row.unit_amount === '')) next.items = ['عنوان، تعداد و مبلغ ردیف‌ها را تکمیل کنید.'];
        if (!Number.isSafeInteger(itemTotal(billItems.value)) || Math.abs(itemTotal(billItems.value)) < Number(form.value.period_installment_count)) next.items = ['جمع مبلغ باید غیرصفر و برای تعداد اقساط کافی باشد.'];
    }
    errors.value = next;
    if (Object.keys(next).length) {
        step.value = 0;
        error.value = Object.values(next).flat().join('؛ '); void focus('[data-finance-error]'); return false;
    }
    return true;
};
const submit = async () => {
    if (busy.value || inquiring.value || lookupLoading.value || uncertain.value) return;
    if (inquiryMode.value && (!inquiry.value || inquiry.value.amount <= 0)) { error.value = 'ابتدا استعلام قبض دارای بدهی را دریافت کنید.'; return; }
    if (expenseMode.value && (!editing.value || Number(form.value.bill_total) !== Number(selected.value?.amount))) {
        form.value.items = [{ title: String(form.value.title || ''), quantity: 1, unit_amount: form.value.bill_total, description: form.value.description || null }];
    }
    if (!validate()) return;
    if (step.value < steps.value.length - 1) { step.value++; await focus('#finance-record-step-title'); return; }
    const action = operation.value || (editing.value ? props.resource.update : props.resource.create); if (!action) return;
    busy.value = true; error.value = '';
    try {
        const body = payloadFor(fields.value, form.value, editing.value ? 'edit' : 'create');
        if (inquiryMode.value && inquiry.value) { body.amount = inquiry.value.amount; body.inquiry_token = inquiry.value.inquiry_token; }
        if (props.resourceKey === 'expenses' && editing.value && String(body.block_id ?? '') === String(selected.value?.block_id ?? '')) delete body.block_id;
        if (!operation.value && ['expenses', 'incomes', 'expense-categories'].includes(props.resourceKey)) body.building_id = Number(buildingId.value);
        if (categoryMode.value) body.parent_id = form.value.parent_id ? Number(form.value.parent_id) : null;
        if (expenseMode.value) {
            body.expense_date = form.value.expense_date;
            body.block_id = form.value.block_id;
            body.distribution_mode = form.value.distribution_mode;
            body.items = billItems.value.map(row => ({title: row.title.trim(), quantity: Number(row.quantity), unit_amount: Number(row.unit_amount), description: row.description || null}));
            body.target_unit_ids = form.value.target_unit_ids;
            body.amount = itemTotal(billItems.value);
        }
        if (expenseMode.value && editing.value && String(body.block_id ?? '') === String(selected.value?.block_id ?? '')) delete body.block_id;
        delete body.category_parent_id;
        if (props.resourceKey === 'loyalty-rules' && !operation.value) { const configuration: CrudRecord = {}; for (const key of ['amount_step', 'minimum_amount', 'maximum_points', 'expires_days']) { if (body[key] !== null) configuration[key] = body[key]; delete body[key]; } body.configuration = Object.keys(configuration).length ? configuration : null; }
        await apiRequest(endpoint(action.url), { csrfToken: props.csrfToken, method: action.method || (editing.value ? 'PATCH' : 'POST'), body: JSON.stringify(body) });
        view.value = 'list'; selected.value = null; operation.value = null; snapshot = JSON.stringify(form.value); await load(page.value); success.value = 'عملیات با موفقیت ثبت شد.';
    } catch (caught) { report(caught); step.value = 0; if (!(caught instanceof ApiError) || caught.status >= 500) { uncertain.value = true; error.value += ' نتیجه ثبت مشخص نیست؛ قبل از تکرار، فهرست را بررسی کنید.'; } }
    finally { busy.value = false; }
};
const remove = async () => {
    if (busy.value || !selected.value || !props.resource.delete || !allowed('delete', selected.value)) return;
    busy.value = true;
    try { await apiRequest(endpoint(props.resource.delete.url), { method: 'DELETE', csrfToken: props.csrfToken }); deleting.value = false; view.value = 'list'; selected.value = null; await load(page.value); if (!rows.value.length && page.value > 1) await load(page.value - 1); success.value = 'سند حذف شد.'; }
    catch (caught) { report(caught); deleting.value = false; }
    finally { busy.value = false; }
};
const beforeLeave = (event: BeforeUnloadEvent) => { if (busy.value || view.value === 'editor' && JSON.stringify(form.value) !== snapshot) { event.preventDefault(); event.returnValue = ''; } };
onMounted(() => { const requested = props.workspace.initial.building_id; buildingId.value = props.workspace.buildings.some(row => String(row.id) === requested) ? requested! : !requested && props.workspace.buildings.length === 1 ? String(props.workspace.buildings[0].id) : ''; void load(); window.addEventListener('beforeunload', beforeLeave); });
onBeforeUnmount(() => { disposed = true; ticket++; window.removeEventListener('beforeunload', beforeLeave); });
</script>

<template>
    <FinanceFrame :title="title" :resource-key="resourceKey" :workspace="workspace" :building-id="buildingId"><div ref="root">
        <p v-if="expenseMode && building?.abilities['invoices.view']"><a class="ownership-button" :href="'/management/operations/expenses?history=1&building_id=' + buildingId">سوابق صورتحساب‌ها و بدهی‌های قبلی واحدها</a></p>
        <div v-if="error" role="alert" tabindex="-1" class="ownership-alert ownership-alert--error" data-finance-error>{{ error }}</div><div v-if="success" role="status" class="ownership-alert ownership-alert--success">{{ success }}</div>
        <template v-if="view === 'list'">
            <section v-if="resourceKey !== 'expenses' || workspace.buildings.length !== 1" class="ownership-card"><div class="ownership-card__heading"><div><h3>انتخاب ساختمان</h3><p>{{ resource.description }}</p></div></div><label class="ownership-field"><span>ساختمان</span><select v-select2 v-model="buildingId" data-finance-building @change="changeBuilding"><option value="">انتخاب ساختمان</option><option v-for="item in workspace.buildings" :key="item.id" :value="String(item.id)">{{ item.title }}</option></select></label><p v-if="!workspace.buildings.length" class="finance-empty">ساختمان قابل دسترسی وجود ندارد.</p></section>
            <section v-if="building" class="ownership-card" :aria-busy="loading"><div class="ownership-card__heading ownership-card__heading--split finance-heading"><div><h3 id="finance-record-list-title" tabindex="-1">{{ title }}</h3><p v-if="listLoaded">{{ money(total) }} مورد ثبت‌شده · {{ scopeLabel }}</p></div><div class="finance-actions"><button type="button" class="ownership-button" :disabled="loading" @click="load(page)">به‌روزرسانی</button><button v-if="canCreate" type="button" class="ownership-button ownership-button--primary" data-finance-create @click="openEditor()">+ {{ resourceKey === 'bank-accounts' ? 'حساب جدید' : resourceKey === 'loyalty-rules' ? 'نسخه جدید قاعده' : resourceKey === 'wallet-payouts' ? 'درخواست برداشت' : resourceKey === 'bill-payments' ? 'ثبت قبض' : 'ثبت جدید' }}</button></div></div>
                <label class="ownership-field"><span>جست‌وجو در همین صفحه</span><input v-model="search" type="search" placeholder="عنوان، شماره یا وضعیت"></label><p v-if="!categoryMode" class="finance-hint">مبالغ به {{ currency }} نمایش داده می‌شوند.</p>
                <div v-if="loading" class="finance-empty" role="status">در حال دریافت اطلاعات…</div><div v-else-if="!listLoaded" class="finance-empty" role="status" data-finance-load-failed>اطلاعات دریافت نشد؛ برای تلاش دوباره «به‌روزرسانی» را بزنید.</div><div v-else-if="!filtered.length" class="finance-empty">{{ search ? 'موردی در این صفحه پیدا نشد.' : categoryMode ? 'هنوز دسته هزینه‌ای ثبت نشده است. برای شروع «ثبت جدید» را بزنید.' : 'هنوز موردی برای این ساختمان ثبت نشده است.' }}</div>
                <div v-else-if="expenseMode" class="finance-period-list">
                    <details v-for="period in filtered" :key="String(period.id)" class="ownership-card">
                        <summary class="ownership-card__heading finance-heading"><strong>{{ period.title }}</strong><span>مجموع دوره: {{ money(Number(period.amount)) }} {{ currency }} · {{ money(Number(period.document_count)) }} صورتحساب</span><span class="ownership-button">جزئیات</span></summary>
                        <div class="finance-table-region"><table class="finance-table"><thead><tr><th>عنوان صورتحساب</th><th>شماره رسید / فاکتور</th><th>مبلغ این دوره</th><th>عملیات</th></tr></thead><tbody>
                            <tr v-for="record in (period.records as CrudRecord[])" :key="String(record.id)"><td>{{ record.title }}</td><td>{{ record.invoice_number || '—' }}</td><td>{{ money(Number(record.period_amount)) }} {{ currency }}</td><td><button type="button" class="ownership-button" @click="selected = record; view = 'detail'; focus('#finance-record-detail-title')">مشاهده صورتحساب</button></td></tr>
                        </tbody><tfoot><tr><th colspan="2">جمع کل دوره</th><td>{{ money(Number(period.amount)) }} {{ currency }}</td><td></td></tr></tfoot></table></div>
                    </details>
                </div>
                <ul v-else-if="cardList" class="operation-record-list" :class="{ 'operation-record-list--compact': categoryMode }" :aria-label="title">
                    <li v-for="row in filtered" :key="String(row.id)">
                        <UiRecordCard :title="rowTitle(row)" :subtitle="categoryMode ? String(readValue(row, 'parent.title') || 'دسته اصلی') : undefined">
                            <template #status><span v-if="cardStatus(row)" class="finance-status" :data-status="cardStatus(row)">{{ cardStatusLabel(row) }}</span></template>
                            <template v-if="!categoryMode" #fields><div v-for="column in cardColumns" :key="column.key"><dt>{{ column.key === 'amount' ? column.label + ' (' + currency + ')' : column.label }}</dt><dd :class="{ 'operation-record__amount': column.key === 'amount' }"><bdi>{{ format(readValue(row, column.key), column.key) }}</bdi></dd></div></template>
                            <template #actions><button type="button" class="ownership-button" data-finance-open :aria-label="'جزئیات ' + rowTitle(row)" @click="selected = row; view = 'detail'; focus('#finance-record-detail-title')">جزئیات و عملیات</button></template>
                        </UiRecordCard>
                    </li>
                </ul>
                <div v-else class="finance-table-region" role="region" :aria-label="title" tabindex="0"><table class="finance-table"><caption class="finance-sr-only">{{ title }} · {{ scopeLabel }}</caption><thead><tr><th v-for="column in resource.columns?.filter(column => !['id', 'building_id', 'created_at'].includes(column.key))" :key="column.key" scope="col">{{ column.label }}</th><th scope="col">عملیات</th></tr></thead><tbody><tr v-for="row in filtered" :key="String(row.id)"><td v-for="column in resource.columns?.filter(column => !['id', 'building_id', 'created_at'].includes(column.key))" :key="column.key"><span v-if="column.key === 'status'" class="finance-status" :data-status="String(row.status)">{{ format(row.status, 'status') }}</span><bdi v-else>{{ format(readValue(row, column.key), column.key) }}</bdi></td><td><button type="button" class="ownership-button" data-finance-open @click="selected = row; view = 'detail'; focus('#finance-record-detail-title')">جزئیات و عملیات</button></td></tr></tbody></table></div>
                <nav v-if="lastPage > 1" class="ownership-actions finance-pagination" aria-label="صفحه‌بندی"><button type="button" class="ownership-button" :disabled="loading || page <= 1" @click="load(page - 1)">صفحه قبل</button><span>صفحه {{ money(page) }} از {{ money(lastPage) }}</span><button type="button" class="ownership-button" :disabled="loading || page >= lastPage" @click="load(page + 1)">صفحه بعد</button></nav>
            </section>
        </template>
        <section v-else-if="view === 'detail' && selected" class="ownership-card"><div class="ownership-card__heading ownership-card__heading--split finance-heading"><div><h3 id="finance-record-detail-title" tabindex="-1">{{ rowTitle(selected) }}</h3><p>{{ scopeLabel }}</p></div><button type="button" class="ownership-button" @click="view = 'list'; focus('#finance-record-list-title')">بازگشت به فهرست</button></div><dl class="finance-review"><template v-for="column in resource.columns" :key="column.key"><dt>{{ column.label }}</dt><dd>{{ format(readValue(selected, column.key), column.key) }}</dd></template><template v-if="selected.description"><dt>توضیحات</dt><dd>{{ selected.description }}</dd></template></dl><template v-if="resourceKey === 'expenses'"><p>واحدها: {{ selected.target_unit_ids ? workspace.units.filter(unit => (selected!.target_unit_ids as number[]).map(String).includes(String(unit.id))).map(unit => unit.label).join('، ') : 'تمام واحدهای دامنه' }}</p><dl class="finance-review"><template v-for="allocation in (selected.period_allocations || []) as any[]" :key="allocation.id"><dt>{{ allocation.charge_period?.title }} · قسط {{ allocation.sequence }}</dt><dd>{{ money(allocation.amount) }} {{ currency }} · {{ labels[allocation.charge_period?.status] || allocation.charge_period?.status }}</dd></template></dl><div v-for="(line, index) in (selected.items || []) as InvoiceItem[]" :key="index" class="finance-line">{{ line.title }} · {{ money(line.quantity) }} × {{ money(line.unit_amount) }} {{ currency }}<p>{{ line.description }}</p></div></template><p v-if="billLocked(selected)" class="finance-hint">یکی از دوره‌های این سند صادر یا بسته شده است؛ تغییر و حذف سند مجاز نیست.</p><div class="ownership-actions"><button v-if="resource.update && allowed('update', selected) && !billLocked(selected)" type="button" class="ownership-button" data-finance-edit @click="openEditor(selected)">ویرایش اطلاعات</button><button v-for="action in visibleActions(selected)" :key="action.key" type="button" class="ownership-button" :class="{ 'ownership-button--primary': !['reject','fail'].includes(action.key), 'finance-danger': ['reject','fail'].includes(action.key) }" :data-finance-action="action.key" @click="openEditor(selected, action)">{{ action.title }}</button><button v-if="resource.delete && allowed('delete', selected) && !billLocked(selected)" type="button" class="ownership-button finance-danger" @click="deleting = true">حذف سند</button></div></section>
        <section v-else-if="view === 'editor'" class="ownership-card finance-editor" aria-labelledby="finance-record-editor-title" :aria-busy="busy"><div class="ownership-card__heading ownership-card__heading--split finance-heading"><div><h3 id="finance-record-editor-title" tabindex="-1">{{ operation?.title || (editing ? 'ویرایش · ' : 'ثبت · ') + title }}</h3><p>{{ scopeLabel }}</p></div><button type="button" class="ownership-button" :disabled="busy" @click="closeEditor()">بازگشت</button></div>
            <nav class="ownership-flow" :style="{ '--finance-steps': steps.length }" aria-label="مراحل ثبت"><span v-for="(label, index) in steps" :key="label" :class="{ 'is-current': step === index, 'is-complete': step > index }" :aria-current="step === index ? 'step' : undefined"><b>{{ index + 1 }}</b>{{ label }}</span></nav><h4 id="finance-record-step-title" tabindex="-1">{{ steps[step] }}</h4>
            <p v-if="automaticExpenseScope" class="finance-hint" data-expense-scope>دامنه هزینه: {{ scopeLabel }} · {{ expenseScopeLabel }}</p>
            <section v-if="inquiryMode" class="ownership-card"><button type="button" class="ownership-button" :disabled="inquiring || busy" @click="inquireBill">{{ inquiring ? 'در حال استعلام…' : 'استعلام قبض' }}</button><dl v-if="inquiry" class="finance-review"><dt>مبلغ بدهی (ریال)</dt><dd>{{ money(inquiry.amount) }}</dd><dt>تاریخ صدور قبض</dt><dd>{{ inquiry.details.date }}</dd><dt>شروع دوره</dt><dd>{{ inquiry.details['info.previousReadingDate'] }}</dd><dt>پایان دوره</dt><dd>{{ inquiry.details['info.currentReadingDate'] }}</dd><dt>شماره دوره</dt><dd>{{ inquiry.details['info.period'] }}</dd></dl><p class="finance-hint">استعلام فقط اطلاعات قبض را دریافت می‌کند و برداشت از کیف پول انجام نمی‌دهد. اعتبار نتیجه ۱۰ دقیقه است.</p></section>
            <form id="finance-record-form" novalidate @submit.prevent="submit"><fieldset :disabled="busy || uncertain"><DynamicForm v-if="!expenseMode && (categoryMode || step < steps.length - 1)" v-model="form" :fields="activeFields" :mode="editing ? 'edit' : 'create'" lookup-base="/management/lookups" :csrf-token="csrfToken" :errors="errors" :group-optional="false" @loading="lookupLoading = $event" /><template v-else-if="step === steps.length - 1"><dl class="finance-review"><dt>{{ categoryMode ? 'دامنه استفاده' : 'ساختمان' }}</dt><dd>{{ scopeLabel }}</dd><template v-for="item in review" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></template><template v-if="operation && !fields.length"><dt>سند</dt><dd>{{ selected ? rowTitle(selected) : '' }}</dd></template></dl><p v-if="categoryMode" class="finance-hint">این دسته پس از ثبت، فقط در همین ساختمان قابل استفاده است. غیرفعال‌کردن دسته اصلی، انتخاب زیر دسته‌های آن را نیز متوقف می‌کند.</p><p v-else-if="operation?.confirm" class="finance-hint">{{ operation.confirm }}</p><p v-else-if="resourceKey === 'wallet-payouts' || resourceKey === 'bill-payments'" class="finance-hint">ثبت این درخواست، مبلغ را در کیف پول ساختمان مسدود می‌کند. پیش از تأیید، مبلغ و اطلاعات مقصد را بررسی کنید.</p><p v-else-if="resourceKey === 'loyalty-rules'" class="finance-hint">نسخه جدیدی از قاعده ساخته می‌شود؛ سوابق نسخه‌های قبلی حفظ می‌شوند.</p></template>
                <template v-if="expenseMode">
                    <DynamicForm v-if="step === 0" :csrf-token="csrfToken" :mode="editing ? 'edit' : 'create'" lookup-base="/management/lookups" v-model="form" :fields="billHeadFields" :errors="errors" :group-optional="false" />
                    <div v-if="step === 0" class="finance-line">
                        <label class="ownership-field"><span>واحدهای مسئول پرداخت</span><select v-select2 name="unit_scope" :value="form.target_unit_ids === null ? 'all' : 'selected'" @change="form.target_unit_ids = ($event.target as HTMLSelectElement).value === 'all' ? null : []"><option value="all">تمام واحدهای دامنه انتخاب‌شده</option><option value="selected">انتخاب یک یا چند واحد</option></select></label>
                        <label v-if="form.target_unit_ids !== null" class="ownership-field"><span>انتخاب واحدها</span><select v-select2 v-model="form.target_unit_ids" multiple name="target_unit_ids"><option v-for="unit in billUnits" :key="unit.id" :value="unit.id">{{ unit.label }}</option></select></label>
                    </div>
                    <p v-else>واحدها: {{ form.target_unit_ids === null ? 'تمام واحدهای دامنه' : billUnits.filter(unit => (form.target_unit_ids as number[]).map(String).includes(String(unit.id))).map(unit => unit.label).join('، ') }}</p>
                    <DynamicForm v-if="step === 0" :csrf-token="csrfToken" :mode="editing ? 'edit' : 'create'" lookup-base="/management/lookups" v-model="form" :fields="billPeriodFields" :errors="errors" :group-optional="false" />
                    <p v-if="directPerUnit" class="finance-hint" role="status">در این روش مبلغ واردشده برای هر واحد انتخاب‌شده است و بین واحدها تقسیم نمی‌شود. در حالت اقساطی، فقط قسط همان دوره برای هر واحد منظور می‌شود.</p>
                    <label class="ownership-field"><span>کل مبلغ قابل پرداخت ({{ currency }})</span><UiNumberInput v-model="form.bill_total as string" name="bill_total" :readonly="step !== 0" step="1" /></label>
                    <label class="ownership-field"><span>مبلغ قابل پرداخت هر قسط ({{ currency }})</span><input name="installment_amount" :value="money(installmentAmount)" readonly dir="ltr"></label>
                    <p v-if="installmentRemainder" class="finance-hint">مبلغ قسط آخر: {{ money(installmentAmount + installmentRemainder) }} {{ currency }}</p>
                    <DynamicForm v-if="step === 0" :csrf-token="csrfToken" :mode="editing ? 'edit' : 'create'" lookup-base="/management/lookups" v-model="form" :fields="fields.filter(field => field.name === 'description')" :errors="errors" :group-optional="false" />
                </template></fieldset>
                <div v-if="discard" class="finance-line" role="alert"><p>تغییرات ذخیره نشده‌اند. خارج می‌شوید؟</p><div class="finance-actions"><button type="button" class="ownership-button" @click="discard = false">ادامه ویرایش</button><button type="button" class="ownership-button finance-danger" @click="closeEditor(true)">خروج بدون ذخیره</button></div></div><div class="ownership-actions finance-pagination"><button v-if="step > 0" type="button" class="ownership-button" :disabled="busy" @click="step--; error = ''; focus('#finance-record-step-title')">مرحله قبل</button><button v-if="uncertain" type="button" class="ownership-button" @click="closeEditor(true); view = 'list'; load()">بررسی وضعیت در فهرست</button><button type="submit" class="ownership-button ownership-button--primary" :disabled="busy || lookupLoading || uncertain" data-finance-save>{{ busy ? 'در حال ثبت…' : step === steps.length - 1 ? 'تأیید و ثبت' : 'ادامه' }}</button></div>
            </form>
        </section>
        <UiConfirmDialog :open="deleting" title="حذف سند" message="این سند حذف شود؟ حذف ممکن است بر سوابق مالی اثر بگذارد." :busy="busy" confirm-label="تأیید حذف" @cancel="!busy && (deleting = false)" @confirm="remove" />
    </div></FinanceFrame>
</template>
