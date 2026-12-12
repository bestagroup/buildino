<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import SupportFrame from '../../../components/management/SupportFrame.vue';
import DynamicForm from '../../../components/management/DynamicForm.vue';
import UiConfirmDialog from '../../../components/management/UiConfirmDialog.vue';
import UiRecordCard from '../../../components/management/UiRecordCard.vue';
import { ApiError, apiRequest } from '../../../lib/management-api';
import { ticketPriorities, type SupportLink } from '../../../lib/support-tickets';
import type { CrudRecord, CrudResource, CrudField } from '../../../types/management';

const props = defineProps<{
    resourceKey: string;
    resource: CrudResource;
    navigation: SupportLink[];
    categories: { id: number; title: string; is_active: boolean }[];
    csrfToken: string;
}>();
const sla = props.resourceKey === 'support-sla';
const noun = sla ? 'سطح خدمت' : 'دسته‌بندی';
const stages = ['اطلاعات '+noun, 'بررسی نهایی'];
const rows = ref<CrudRecord[]>([]);
const form = ref<CrudRecord>({});
const selected = ref<CrudRecord | null>(null);
const view = ref<'list'|'detail'|'editor'>('list');
const step = ref(0), search = ref(''), busy = ref(false), discard = ref(false);
const errors = ref<Record<string,string[]>>({}), error = ref(''), success = ref('');
const uncertain = ref(false);
let snapshot = '';
const heading = ref<HTMLElement>();
const focusHeading = async () => { await nextTick(); heading.value?.focus(); };
const categoryName = (id: unknown) => id ? props.categories.find(c => c.id === Number(id))?.title || 'دسته نامشخص' : 'پیش‌فرض همه دسته‌ها';
const title = (row: CrudRecord) => sla ? categoryName(row.support_category_id) : String(row.title);
const filtered = computed(() => rows.value.filter(row => [
    title(row), row.description, ticketPriorities[String(row.priority)],
].join(' ').includes(search.value.trim())));
const fields = computed<CrudField[]>(() => (props.resource.fields || []).map(field => {
    switch (field.name) {
        case 'support_category_id':
            return { ...field, lookup: undefined, help: 'با خالی گذاشتن دسته، زمان پیش‌فرض این اولویت تعیین می‌شود.',
                options: props.categories.filter(c => c.is_active || c.id === selected.value?.support_category_id)
                    .map(c => ({ value: c.id, label: c.title + (c.is_active ? '' : ' (غیرفعال)') })) };
        case 'first_response_minutes':
        case 'resolution_minutes':
            return { ...field, min: 1, max: 525600, step: 1 };
        case 'title': return { ...field, maxlength: 255 };
        case 'description': return { ...field, maxlength: 5000 };
        default: return field;
    }
}));
function display(field: CrudField) {
    const value = form.value[field.name];
    if (field.name === 'support_category_id') return categoryName(value);
    if (field.name === 'priority') return ticketPriorities[String(value)];
    if (field.type === 'checkbox') return value ? 'فعال' : 'غیرفعال';
    return value || '—';
}
async function load() {
    busy.value = true;
    error.value = '';
    rows.value = [];
    try {
        const response = await apiRequest<{data: CrudRecord[]}>(props.resource.list!.url, { csrfToken: props.csrfToken });
        rows.value = response.data;
        uncertain.value = false;
    } catch {
        error.value = 'دریافت فهرست انجام نشد. دوباره تلاش کنید.';
    } finally { busy.value = false; }
}
function open(row: CrudRecord | null, mode: 'detail'|'editor') {
    selected.value = row;
    form.value = Object.fromEntries(fields.value.map(f => [f.name, row?.[f.name] ?? f.default ?? '']));
    snapshot = JSON.stringify(form.value);
    step.value = 0;
    view.value = mode;
    success.value = error.value = '';
    errors.value = {};
    void focusHeading();
}
function changed() {
    return view.value === 'editor' && JSON.stringify(form.value) !== snapshot;
}
function close(force = false) {
    if (busy.value) return;
    if (!force && changed()) { discard.value = true; return; }
    discard.value = false;
    view.value = 'list';
    error.value = '';
    if (uncertain.value) void load();
    void focusHeading();
}
function beforeLeave(event: BeforeUnloadEvent) {
    if (changed()) { event.preventDefault(); event.returnValue = ''; }
}
onMounted(() => { void load(); window.addEventListener('beforeunload', beforeLeave); });
onBeforeUnmount(() => window.removeEventListener('beforeunload', beforeLeave));

function validate() {
    const problems: Record<string,string[]> = {};
    for (const f of fields.value) {
        const text = String(form.value[f.name] ?? '').trim();
        if (f.required && !text) problems[f.name] = ['این فیلد الزامی است.'];
        else if (f.type === 'number' && (!Number.isInteger(Number(text)) || Number(text) < 1 || Number(text) > 525600))
            problems[f.name] = ['زمان را بین ۱ تا ۵۲۵٬۶۰۰ دقیقه وارد کنید.'];
        else if (f.maxlength && text.length > f.maxlength) problems[f.name] = ['حداکثر طول مجاز '+f.maxlength+' نویسه است.'];
    }
    if (sla && rows.value.some(r => r.id !== selected.value?.id && r.priority === form.value.priority
        && Number(r.support_category_id) === Number(form.value.support_category_id))) {
        problems.priority = ['برای این دسته و اولویت سطح خدمت ثبت شده است. همان مورد را ویرایش کنید.'];
    }
    errors.value = problems;
    return Object.keys(problems).length === 0;
}
async function save() {
    const operation = selected.value ? props.resource.update : props.resource.create;
    if (view.value !== 'editor' || busy.value || uncertain.value || !operation) return;
    error.value = '';
    if (!validate()) {
        step.value = 0;
        await nextTick();
        document.querySelector<HTMLElement>('.finance-editor [aria-invalid="true"]')?.focus();
        return;
    }
    if (!step.value) { step.value = 1; await focusHeading(); return; }
    busy.value = true;
    const body = { ...form.value };
    if (sla) {
        body.support_category_id = Number(body.support_category_id) || null;
        body.first_response_minutes = Number(body.first_response_minutes);
        body.resolution_minutes = Number(body.resolution_minutes);
    }
    try {
        const { data } = await apiRequest<{data: CrudRecord}>(operation.url.replace('{id}', String(selected.value?.id)), {
            csrfToken: props.csrfToken, method: operation.method, body: JSON.stringify(body),
        });
        rows.value = [data, ...rows.value.filter(r => r.id !== data.id)];
        search.value = '';
        view.value = 'list';
        success.value = noun+' ذخیره شد.';
    } catch (e) {
        uncertain.value = !(e instanceof ApiError) || e.status >= 500;
        errors.value = e instanceof ApiError ? e.errors : {};
        error.value = e instanceof ApiError && !uncertain.value ? e.message
            : 'نتیجه ثبت مشخص نیست. پیش از تلاش دوباره فهرست را بررسی کنید.';
        step.value = 0;
    } finally { busy.value = false; await focusHeading(); }
}
</script>

<template>
    <SupportFrame :title="resource.title" :resource-key="resourceKey" :navigation="navigation"
        :description="resource.description + ' · تنظیمات سراسری'">
        <p v-if="error" class="ownership-alert ownership-alert--error" role="alert">{{ error }}</p>
        <p v-if="success" class="ownership-alert ownership-alert--success" role="status">{{ success }}</p>
        <section v-if="view === 'list'" class="ownership-card" :aria-busy="busy">
            <header class="ownership-card__heading ownership-card__heading--split finance-heading">
                <div><h3 ref="heading" tabindex="-1">{{ sla ? 'سطوح خدمت' : 'دسته‌بندی‌ها' }}</h3>
                    <p>{{ filtered.length.toLocaleString('fa-IR') }} مورد</p></div>
                <div class="finance-actions">
                    <button class="ownership-button" :disabled="busy" @click="load">به‌روزرسانی</button>
                    <button v-if="resource.create" class="ownership-button ownership-button--primary"
                        :disabled="busy || !!error" @click="open(null,'editor')">+ ثبت {{ noun }} جدید</button>
                </div>
            </header>
            <label class="ownership-field"><span>جست‌وجو</span>
                <input v-model="search" type="search" :placeholder="sla ? 'دسته یا اولویت' : 'عنوان یا توضیحات'">
            </label>
            <p v-if="busy" class="finance-empty" role="status">در حال دریافت فهرست…</p>
            <p v-else-if="!filtered.length && !error" class="finance-empty">{{ search ? 'موردی پیدا نشد.' : 'هنوز موردی ثبت نشده است.' }}</p>
            <ul v-else class="operation-record-list">
                <li v-for="row in filtered" :key="row.id">
                    <UiRecordCard :title="title(row)" :subtitle="sla ? 'اولویت '+ticketPriorities[String(row.priority)] : undefined">
                        <template #status><span class="finance-status" :data-status="row.is_active ? 'active' : 'inactive'">{{ row.is_active ? 'فعال' : 'غیرفعال' }}</span></template>
                        <template v-if="sla" #fields>
                            <div><dt>پاسخ اولیه</dt><dd>{{ row.first_response_minutes }} دقیقه</dd></div>
                            <div><dt>حل تیکت</dt><dd>{{ row.resolution_minutes }} دقیقه</dd></div>
                        </template>
                        <template #actions>
                            <button class="ownership-button" @click="open(row,'detail')">جزئیات</button>
                            <button v-if="resource.update" class="ownership-button" @click="open(row,'editor')">ویرایش</button>
                        </template>
                    </UiRecordCard>
                </li>
            </ul>
        </section>
        <section v-else class="ownership-card finance-editor" :aria-busy="busy">
            <header class="ownership-card__heading ownership-card__heading--split finance-heading">
                <h3 ref="heading" tabindex="-1">{{ view === 'detail' ? 'جزئیات' : selected ? 'ویرایش' : 'ثبت' }} {{ noun }}</h3>
                <button class="ownership-button" :disabled="busy" @click="close(uncertain)">بازگشت به فهرست</button>
            </header>
            <nav v-if="view === 'editor'" class="ownership-flow" style="--finance-steps:2" aria-label="مراحل ثبت">
                <span v-for="(label,index) in stages" :key="label" :aria-current="index === step ? 'step' : undefined"
                    :class="{'is-current':index === step,'is-complete':index < step}"><b>{{ index+1 }}</b>{{ label }}</span>
            </nav>
            <form novalidate @submit.prevent="save">
                <fieldset v-if="view === 'editor' && !step" :disabled="busy || uncertain">
                    <DynamicForm v-model="form" :mode="selected ? 'edit' : 'create'" :fields="fields" :errors="errors"
                        lookup-base="/management/lookups" :csrf-token="csrfToken" :group-optional="false" select2 />
                </fieldset>
                <dl v-else class="finance-review">
                    <template v-for="field in fields" :key="field.name"><dt>{{ field.label }}</dt><dd>{{ display(field) }}</dd></template>
                </dl>
                <div v-if="view === 'editor'" class="ownership-actions finance-pagination">
                    <button v-if="step" type="button" class="ownership-button" :disabled="busy" @click="step=0">مرحله قبل</button>
                    <button type="submit" class="ownership-button ownership-button--primary" :disabled="busy || uncertain">{{ busy ? 'در حال ثبت…' : step ? 'تأیید و ثبت' : 'ادامه' }}</button>
                </div>
                <div v-else-if="resource.update" class="ownership-actions">
                    <button type="button" class="ownership-button" @click="open(selected,'editor')">ویرایش</button>
                </div>
            </form>
        </section>
        <UiConfirmDialog :open="discard" title="خروج از فرم" message="تغییرات ذخیره نشده‌اند. از فرم خارج می‌شوید؟"
            confirm-label="خروج بدون ذخیره" @cancel="discard=false" @confirm="close(true)" />
    </SupportFrame>
</template>
