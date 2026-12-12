<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import FinanceFrame from '../../../components/management/FinanceFrame.vue';
import DynamicForm from '../../../components/management/DynamicForm.vue';
import UiRecordCard from '../../../components/management/UiRecordCard.vue';
import UiConfirmDialog from '../../../components/management/UiConfirmDialog.vue';
import UiSwitch from '../../../components/management/UiSwitch.vue';
import { vSelect2 } from '../../../directives/select2';
import { ApiError, apiRequest } from '../../../lib/management-api';
import type { CrudRecord, CrudResource, CrudField } from '../../../types/management';

type Building = { id: number; title: string; abilities: Record<string, boolean>; blocks: {id:number; title:string}[] };
type Delivery = { id:number; unit_number:string; delivered:number; read_at:string|null };
type Preference = {notification_type:string; channel:string; is_enabled:boolean};
const props = defineProps<{
    resourceKey:string; csrfToken:string; resource:CrudResource & { show?: {url:string} };
    workspace:{
        buildings:Building[]; initial:number; timezone:string;
        units:{value:number; label:string; building_id:number}[];
        navigation:{key:string; title:string; url:string}[];
        groups:{title:string; resources:string[]}[];
    };
}>();
const notice = props.resourceKey === 'announcements', documentMode = props.resourceKey === 'documents';
const personal = props.resourceKey === 'notification-preferences';
const noun = notice ? 'اطلاعیه' : documentMode ? 'سند' : 'صورت‌جلسه';
const buildings = props.workspace.buildings;
const buildingId = ref(String(buildings.find(b => b.id === props.workspace.initial)?.id ?? (buildings.length === 1 ? buildings[0].id : '')));
const building = computed(() => buildings.find(b => String(b.id) === buildingId.value));
const units = computed(() => props.workspace.units.filter(u => u.building_id === building.value?.id));
const view = ref<'list'|'editor'|'detail'|'publish'|'report'>('list');
watch(view, async () => {
    await nextTick();
    document.querySelector<HTMLElement>('.finance-page h2')?.scrollIntoView({block:'start'});
});
const rows = ref<CrudRecord[]>([]), selected = ref<CrudRecord>({}), form = ref<CrudRecord>({});
const page = ref(1), last = ref(1), search = ref(''), review = ref(false), block = ref('');
const busy = ref(false), ready = ref(false), error = ref(''), success = ref('');
const errors = ref<Record<string,string[]>>({}), deliveries = ref<Delivery[]>([]);
const confirm = ref<'delete'|'discard'|'publish'|null>(null);
const filtered = computed(() => rows.value.filter(r => [r.title,r.meeting_number,r.document_number].join(' ').includes(search.value.trim())));
const target = computed(() => building.value?.blocks.find(b => String(b.id) === block.value)?.title || 'همه واحدهای ساختمان');
const preferences = ref<Preference[]>([]), channel = ref('database');
const channels:Record<string,string> = { database:'داخل سامانه', sms:'پیامک', email:'ایمیل', push:'اعلان دستگاه' };
const types:Record<string,string> = {
    'announcement.published':'انتشار اطلاعیه', 'guest.registered':'ثبت مهمان', 'invoice.issued':'صدور صورتحساب',
    'invoice.due_reminder':'یادآوری سررسید', 'payment.verified':'تأیید پرداخت', 'reservation.created':'ثبت رزرو',
    'reservation.approved':'تأیید رزرو', 'reservation.reminder':'یادآوری رزرو', 'support.assigned':'ارجاع تیکت',
    'support.message':'پیام پشتیبانی', 'support.resolved':'حل تیکت',
};
const channelRows = computed(() => preferences.value.filter(p => p.channel === channel.value));
const base = props.resource.list?.url.split('?')[0] ?? props.resource.show!.url;
const call = <T,>(path = '', method = 'GET', body?:unknown) => apiRequest<T>(base + path, {
    csrfToken:props.csrfToken, method, body:body ? JSON.stringify(body) : undefined,
});
function resetMessages() { error.value = ''; success.value = ''; errors.value = {}; }
async function run(action:()=>Promise<void>) {
    if (busy.value) return;
    busy.value = true;
    resetMessages();
    try { await action(); }
    catch (e) {
        if (e instanceof ApiError) errors.value = e.errors;
        error.value = Object.values(errors.value).flat().join(' · ') || (e instanceof Error ? e.message : 'درخواست انجام نشد.');
        review.value = false;
    } finally { busy.value = false; confirm.value = null; }
}
async function load(number = 1) {
    ready.value = false;
    rows.value = [];
    search.value = '';
    view.value = 'list';
    if (personal) {
        const {data} = await call<{data:Preference[]}>();
        preferences.value = Object.keys(channels).flatMap(c => {
            const saved = data.filter(p => p.channel === c);
            return [...new Set([...Object.keys(types), ...saved.map(p => p.notification_type)])].map(t => ({
                notification_type:t, channel:c, is_enabled:saved.find(p => p.notification_type === t)?.is_enabled ?? true,
            }));
        });
        preferences.value.forEach(p => initialPreferences.set(prefKey(p),p.is_enabled));
    } else if (building.value) {
        const result = await call<{data:CrudRecord[]; last_page:number}>('?per_page=20&page='+number+'&building_id='+building.value.id);
        rows.value = result.data;
        page.value = number;
        last.value = result.last_page;
    }
    ready.value = true;
}
onMounted(() => run(() => load()));
const fields = computed<CrudField[]>(() => (props.resource.fields || [])
    .filter(f => !['building_id','published_at'].includes(f.name))
    .filter(f => f.name !== 'documentable_id' || form.value.documentable_type === 'unit')
    .map(f => {
        if (f.name === 'documentable_type') return {...f, label:'سند مربوط به'};
        if (f.name === 'documentable_id') return {...f, type:'select', label:'واحد', options:units.value};
        return f;
    }));
watch(() => form.value.documentable_type, () => {
    if (!selected.value.id && documentMode) form.value.documentable_id = null;
}, {flush:'sync'});
function localDate(value:unknown, dateOnly:boolean) {
    if (/^\d{4}-\d{2}-\d{2}$/.test(String(value))) return String(value);
    const parts = new Intl.DateTimeFormat('sv-SE', { timeZone:props.workspace.timezone, dateStyle:'short', ...(dateOnly ? {} : {timeStyle:'short' as const}) });
    return parts.format(new Date(String(value))).replace(' ', 'T');
}
function open(row:CrudRecord, next:'detail'|'editor'|'publish'|'report') {
    resetMessages();
    selected.value = row;
    review.value = false;
    block.value = '';
    const values:CrudRecord = {type:'general', priority:'normal', documentable_type:'building'};
    for (const f of props.resource.fields || []) {
        const value = row[f.name] ?? f.default ?? values[f.name] ?? null;
        values[f.name] = value && f.type?.startsWith('date') ? localDate(value, f.type === 'date') : value;
    }
    if (documentMode && row.id) values.documentable_type = String(row.documentable_type).toLowerCase().endsWith('unit') ? 'unit' : 'building';
    form.value = values;
    view.value = next;
}
function display(f:CrudField, value:unknown) {
    if (value == null || value === '') return '—';
    if (f.type === 'checkbox') return value ? 'فعال' : 'غیرفعال';
    if (f.type?.startsWith('date')) {
        const [date, time] = String(value).split(/[ T]/);
        const day = new Date(date+'T12:00:00Z').toLocaleDateString('fa-IR', {timeZone:'UTC'});
        return time ? day+' '+time.slice(0,5) : day;
    }
    return f.options?.find(o => String(o.value) === String(value))?.label ?? value;
}
function save() {
    if (!review.value) {
        const missing = fields.value.find(f => f.required && !String(form.value[f.name] ?? '').trim());
        if (missing) { errors.value = {[missing.name]:['این فیلد الزامی است.']}; return; }
        resetMessages(); review.value = true; return;
    }
    run(async () => {
        const id = selected.value.id;
        const body:CrudRecord = {};
        for (const f of fields.value) {
            if (id && f.readonly_on_edit) continue;
            const value = form.value[f.name];
            if (notice && ['type','priority'].includes(f.name) && !value) continue;
            if (id && f.type?.startsWith('date') && selected.value[f.name] && value === localDate(selected.value[f.name], f.type === 'date')) {
                body[f.name] = f.type === 'date' ? value : String(value)+':'+String(selected.value[f.name]).slice(17,19);
            } else {
                body[f.name] = value === '' ? null : value;
            }
        }
        if (!id && !documentMode) body.building_id = building.value!.id;
        if (!id && documentMode && body.documentable_type === 'building') body.documentable_id = building.value!.id;
        await call(id ? '/'+id : '', id ? 'PATCH' : 'POST', body);
        success.value = notice ? 'پیش‌نویس ذخیره شد. برای ارسال، انتشار را انتخاب کنید.' : noun+' ذخیره شد.';
        await load(id ? page.value : 1);
    });
}
function confirmed() {
    if (confirm.value === 'discard') { confirm.value = null; view.value = 'list'; resetMessages(); return; }
    run(async () => {
        const path = '/'+selected.value.id;
        if (confirm.value === 'delete') {
            await call(path, 'DELETE');
            success.value = noun+' حذف شد.';
            await load(rows.value.length === 1 ? Math.max(page.value-1,1) : page.value);
        } else {
            const result = await call<{data:Delivery[]}>(path+'/publish','POST',{block_id:block.value || null});
            deliveries.value = result.data;
            success.value = 'اطلاعیه منتشر شد.';
            await load(page.value);
            view.value = 'report';
        }
    });
}
function report(row:CrudRecord) {
    run(async () => {
        const result = await call<{data:Delivery[]}>('/'+row.id+'/deliveries');
        deliveries.value = result.data;
        open(row,'report');
    });
}
function back() {
    if (view.value === 'editor') confirm.value = 'discard';
    else { resetMessages(); view.value = 'list'; }
}
function subtitle(row:CrudRecord) {
    if (documentMode) return [String(row.documentable_type).toLowerCase().endsWith('unit')
        ? units.value.find(u => u.value === row.documentable_id)?.label : 'ساختمان',row.document_number].filter(Boolean).join(' · ');
    const date = notice ? row.published_at : row.meeting_at;
    return [row.meeting_number, date ? new Date(String(date)).toLocaleDateString('fa-IR',{timeZone:props.workspace.timezone}) : ''].filter(Boolean).join(' · ');
}
function reportTime(value:string) {
    return display({name:'read_at',label:'مشاهده',type:'datetime-local'}, value);
}
const initialPreferences = new Map<string,boolean>();
const prefKey = (p:Preference) => p.channel+':'+p.notification_type;
function savePreferences() {
    run(async () => {
        const changes = preferences.value.filter(p => p.is_enabled !== initialPreferences.get(prefKey(p)));
        if (changes.length) await call('', 'PUT', {preferences:changes});
        changes.forEach(p => initialPreferences.set(prefKey(p),p.is_enabled));
        success.value = 'تنظیمات ذخیره شد.';
    });
}
</script>
<template>
    <FinanceFrame :title="resource.title" :resource-key="resourceKey" :workspace="workspace"
        section="اطلاع‌رسانی و اسناد" :building-id="personal ? String(workspace.initial || '') : buildingId">
        <p v-if="success" role="status" class="ownership-alert ownership-alert--success">{{ success }}</p>
        <p v-if="error" role="alert" class="ownership-alert ownership-alert--error">{{ error }}</p>
        <p v-if="busy" role="status">در حال پردازش…</p>
        <button v-if="!ready && !busy" class="ownership-button" @click="run(() => load())">تلاش مجدد</button>
        <section v-if="personal && ready" class="ownership-card">
            <h3>کانال دریافت اعلان</h3>
            <p>این تنظیمات برای حساب شما در همه ساختمان‌هاست. دریافت هر پیام به کانال‌های پشتیبانی‌شده در سامانه بستگی دارد.</p>
            <label for="channel">کانال</label>
            <select id="channel" v-model="channel" v-select2 :disabled="busy">
                <option v-for="(label,key) in channels" :key="key" :value="key">{{ label }}</option>
            </select>
            <div class="content-switches">
                <UiSwitch v-for="item in channelRows" :key="item.channel+item.notification_type" v-model="item.is_enabled"
                    :label="types[item.notification_type] || item.notification_type" :disabled="busy" />
            </div>
            <div class="ownership-actions">
                <button class="ownership-button ownership-button--primary" :disabled="busy" @click="savePreferences">ذخیره تنظیمات</button>
            </div>
        </section>
        <template v-else-if="!personal && view === 'list'">
            <section v-if="buildings.length !== 1" class="ownership-card">
                <template v-if="buildings.length">
                    <label for="content-building">ساختمان</label>
                    <select id="content-building" v-select2 v-model="buildingId" :disabled="busy" @change="run(() => load())">
                        <option value="">انتخاب ساختمان</option>
                        <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.title }}</option>
                    </select>
                </template>
                <p v-else>ساختمانی با دسترسی لازم در اختیار شما نیست.</p>
            </section>
            <section v-if="building && ready" class="ownership-card" :aria-busy="busy">
                <header class="ownership-card__heading ownership-card__heading--split finance-heading">
                    <h3>فهرست {{ resource.title }}</h3>
                    <button v-if="building.abilities.create" class="ownership-button ownership-button--primary" :disabled="busy" @click="open({},'editor')">ثبت {{ noun }} جدید</button>
                </header>
                <label class="ownership-field"><span>جست‌وجو در این صفحه</span><input type="search" v-model="search" placeholder="عنوان یا شماره"></label>
                <p v-if="!filtered.length">{{ search ? 'موردی پیدا نشد.' : 'هنوز موردی ثبت نشده است.' }}</p>
                <ul v-else class="operation-record-list">
                    <li v-for="row in filtered" :key="row.id">
                        <UiRecordCard :title="String(row.title)" :subtitle="subtitle(row)">
                            <template v-if="notice" #status><span class="finance-status">{{ row.published_at ? 'منتشرشده' : row.is_active ? 'پیش‌نویس' : 'غیرفعال' }}</span></template>
                            <template #actions>
                                <button class="ownership-button" :disabled="busy" @click="open(row,'detail')">جزئیات</button>
                                <button v-if="building.abilities.update && !row.published_at" class="ownership-button" :disabled="busy" @click="open(row,'editor')">ویرایش</button>
                                <button v-if="notice && row.published_at" class="ownership-button" :disabled="busy" @click="report(row)">گزارش خواندن</button>
                                <button v-if="notice && !row.published_at && row.is_active && building.abilities.update" class="ownership-button ownership-button--primary" :disabled="busy" @click="open(row,'publish')">انتشار</button>
                                <button v-if="building.abilities.delete && !row.published_at" class="ownership-button finance-danger" :disabled="busy" @click="selected = row; confirm = 'delete'">حذف</button>
                            </template>
                        </UiRecordCard>
                    </li>
                </ul>
                <nav v-if="last > 1" class="ownership-actions finance-pagination" aria-label="صفحه‌بندی">
                    <button class="ownership-button" :disabled="busy || page === 1" @click="run(() => load(page-1))">صفحه قبل</button>
                    <span>{{ page }} از {{ last }}</span>
                    <button class="ownership-button" :disabled="busy || page === last" @click="run(() => load(page+1))">صفحه بعد</button>
                </nav>
            </section>
        </template>
        <section v-else-if="!personal" class="ownership-card finance-editor">
            <header class="ownership-card__heading ownership-card__heading--split finance-heading">
                <h3>{{ view === 'editor' ? (selected.id ? 'ویرایش ' : 'ثبت ') + noun : (view === 'report' ? 'گزارش خواندن · ' : '') + selected.title }}</h3>
                <button class="ownership-button" :disabled="busy" @click="back">بازگشت به فهرست</button>
            </header>
            <nav v-if="view === 'editor'" class="ownership-flow" style="--finance-steps:2" aria-label="مراحل ثبت">
                <span :class="review ? 'is-complete' : 'is-current'">اطلاعات {{ noun }}</span>
                <span :class="{'is-current':review}">بازبینی و تأیید</span>
            </nav>
            <form v-if="view === 'editor' && !review" @submit.prevent="save">
                <fieldset :disabled="busy">
                    <DynamicForm v-model="form" :fields="fields" :mode="selected.id ? 'edit' : 'create'" :errors="errors"
                        lookup-base="/management/lookups" :csrf-token="csrfToken" :group-optional="false" select2 />
                </fieldset>
                <div class="ownership-actions"><button type="submit" class="ownership-button ownership-button--primary">ادامه</button></div>
            </form>
            <div v-else-if="view === 'report'" class="finance-table-region">
                <table class="finance-table"><thead><tr><th>واحد</th><th>وضعیت</th><th>اولین مشاهده</th></tr></thead>
                    <tbody><tr v-for="row in deliveries" :key="row.id"><td>{{ row.unit_number }}</td>
                        <td>{{ row.read_at ? 'خوانده شده' : row.delivered ? 'خوانده نشده' : 'بدون تحویل' }}</td>
                        <td>{{ row.read_at ? reportTime(row.read_at) : '—' }}</td>
                    </tr></tbody>
                </table>
                <p v-if="!deliveries.length">گزارشی برای این اطلاعیه وجود ندارد.</p>
            </div>
            <template v-else>
                <dl class="operation-record__fields">
                    <div v-for="f in fields" :key="f.name"><dt>{{ f.label }}</dt><dd class="content-value">{{ display(f,form[f.name]) }}</dd></div>
                </dl>
                <div v-if="view === 'editor'" class="ownership-actions finance-pagination">
                    <button class="ownership-button" :disabled="busy" @click="review=false">مرحله قبل</button>
                    <button class="ownership-button ownership-button--primary" :disabled="busy" @click="save">{{ notice ? 'ذخیره پیش‌نویس' : 'تأیید و ثبت' }}</button>
                </div>
                <template v-if="view === 'publish'">
                    <label for="audience">مخاطبان اطلاعیه</label>
                    <select id="audience" v-select2 v-model="block" :disabled="busy">
                        <option value="">همه واحدهای ساختمان</option>
                        <option v-for="b in building?.blocks" :key="b.id" :value="String(b.id)">{{ b.title }}</option>
                    </select>
                    <div class="ownership-actions"><button class="ownership-button ownership-button--primary" :disabled="busy" @click="confirm='publish'">انتشار اطلاعیه</button></div>
                </template>
            </template>
        </section>
        <UiConfirmDialog :open="!!confirm" :busy="busy" :title="confirm === 'delete' ? 'حذف '+noun : confirm === 'publish' ? 'انتشار اطلاعیه' : 'خروج از فرم'"
            :message="confirm === 'delete' ? '«'+selected.title+'» حذف شود؟' : confirm === 'publish' ? 'اطلاعیه برای '+target+' منتشر شود؟ پس از انتشار امکان ویرایش وجود ندارد.' : 'بدون ذخیره از فرم خارج می‌شوید؟'"
            @cancel="!busy && (confirm=null)" @confirm="confirmed" />
    </FinanceFrame>
</template>
<style scoped>
.content-switches { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr)); gap:1rem; margin-block:1.5rem }
.content-value { white-space:pre-wrap; overflow-wrap:anywhere }
</style>
