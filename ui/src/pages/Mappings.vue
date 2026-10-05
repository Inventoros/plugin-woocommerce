<script setup>
// Review and change which WooCommerce record stands for which Inventoros record.
import { reactive, ref } from 'vue';
import { t } from '../i18n.js';
import { action, ago, mappingVariant, post, withQuery } from '../lib/shared.js';
import WooCommerceNav from '../components/WooCommerceNav.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link, router },
    ui: { PageHeader, Card, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'WooCommerce mappings' },
    connections: { type: Array, default: () => [] },
    connection: { type: Object, default: null },
    entity: { type: String, default: 'product' },
    status: { type: String, default: null },
    search: { type: String, default: '' },
    rows: { type: Array, default: () => [] },
    counts: { type: Object, default: () => ({}) },
    pagination: { type: Object, default: () => ({ page: 1, perPage: 50, total: 0 }) },
    warehouses: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const entities = [
    ['product', 'mappings.products'],
    ['order', 'mappings.orders'],
];
const statuses = ['conflict', 'suggested', 'unmatched', 'pending', 'mapped', 'ignored'];

const query = ref(props.search);
const skus = reactive({});
const errors = reactive({});

const go = (params) => router.get(withQuery(window.location.href, { page: null, ...params }), {}, { preserveScroll: true });
const totalPages = () => Math.max(1, Math.ceil(props.pagination.total / props.pagination.perPage));
const total = () => Object.values(props.counts).reduce((sum, count) => sum + count, 0);

const run = (row, verb, data = {}) =>
    post(action(props.urls, `mappings/${row.id}/${verb}`), data, {
        onError: (bag) => {
            errors[row.id] = Object.values(bag)[0];
        },
        onSuccess: () => {
            delete errors[row.id];
        },
    });

const link = (row) => run(row, 'link', { sku: skus[row.id] ?? '' });
const confirmAll = () => post(action(props.urls, `connections/${props.connection.id}/confirm-all`));
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="woocommerce-page">
            <PageHeader :title="t('mappings.title')" :description="t('mappings.description')">
                <template #actions>
                    <Button v-if="canManage && connection && entity === 'product' && counts.suggested" @click="confirmAll">
                        {{ t('mappings.confirmAll') }} ({{ counts.suggested }})
                    </Button>
                </template>
            </PageHeader>

            <WooCommerceNav :urls="urls" current="mappings" :connection="connection?.id ?? null" />

            <Card v-if="!connection">
                <p class="woocommerce-empty">{{ t('mappings.noStore') }}</p>
            </Card>

            <template v-else>
                <div class="woocommerce-spread">
                    <div class="woocommerce-row">
                        <label v-if="connections.length > 1" class="woocommerce-row">
                            <span class="woocommerce-label">{{ t('mappings.store') }}</span>
                            <select class="woocommerce-select" :value="connection.id" @change="go({ connection: $event.target.value, status: null, search: null })">
                                <option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }} ({{ item.store_url }})</option>
                            </select>
                        </label>
                        <div class="woocommerce-chips" role="tablist">
                            <Link
                                v-for="[value, label] in entities"
                                :key="value"
                                class="woocommerce-chip"
                                role="tab"
                                :aria-current="entity === value ? 'true' : null"
                                :href="withQuery(urls.mappings, { connection: connection.id, entity: value })"
                                preserve-scroll
                            >
                                {{ t(label) }}
                            </Link>
                        </div>
                    </div>
                    <form class="woocommerce-row" role="search" @submit.prevent="go({ search: query })">
                        <label class="woocommerce-visually-hidden" for="woocommerce-map-search">{{ t('mappings.search') }}</label>
                        <input id="woocommerce-map-search" v-model="query" class="woocommerce-input woocommerce-input--compact" type="search" :placeholder="t('mappings.search')" />
                    </form>
                </div>

                <div class="woocommerce-chips">
                    <button type="button" class="woocommerce-chip" :aria-current="status === null ? 'true' : null" @click="go({ status: null })">
                        {{ t('mappings.all') }} ({{ total() }})
                    </button>
                    <button
                        v-for="value in statuses.filter((s) => counts[s])"
                        :key="value"
                        type="button"
                        class="woocommerce-chip"
                        :aria-current="status === value ? 'true' : null"
                        @click="go({ status: value })"
                    >
                        {{ t(`statuses.${value}`) }} ({{ counts[value] }})
                    </button>
                </div>

                <p v-if="entity === 'product'" class="woocommerce-muted">{{ t('mappings.productsHint') }}</p>

                <div class="woocommerce-table-wrap">
                    <table v-if="rows.length" class="woocommerce-table">
                        <thead>
                            <tr>
                                <th>{{ t('mappings.woocommerce') }}</th>
                                <th>{{ t('mappings.inventoros') }}</th>
                                <th>{{ t('mappings.status') }}</th>
                                <th v-if="canManage">{{ t('mappings.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td>
                                    <div>{{ row.external_label || row.external_id }}</div>
                                    <div class="woocommerce-faint">
                                        <span v-if="row.sku" class="woocommerce-mono">{{ row.sku }}</span>
                                        <span v-if="row.sku"> · </span>
                                        <span class="woocommerce-mono">#{{ row.external_id }}</span>
                                        <span v-if="row.woo_type"> · {{ t(`mappings.wooTypes.${row.woo_type}`) }}</span>
                                        <span v-if="row.price"> · {{ row.price }}</span>
                                        <span v-if="row.order_status"> · {{ t(`orderStatuses.${row.order_status}`) }}</span>
                                    </div>
                                    <div v-if="row.entity === 'product'" class="woocommerce-faint">
                                        <template v-if="row.manage_stock === true">{{ t('mappings.wooStock', { count: row.stock_quantity ?? 0 }) }}</template>
                                        <template v-else-if="row.manage_stock === 'parent'">{{ t('mappings.stockOnParent') }}</template>
                                        <template v-else>{{ t('mappings.stockNotManaged') }}</template>
                                    </div>
                                </td>
                                <td>
                                    <template v-if="row.internal">
                                        <Link v-if="row.internal.url" class="woocommerce-link" :href="row.internal.url">{{ row.internal.label }}</Link>
                                        <span v-else>{{ row.internal.label }}</span>
                                        <div class="woocommerce-faint">
                                            <span v-if="row.internal.sku" class="woocommerce-mono">{{ row.internal.sku }}</span>
                                            <span v-if="row.internal.stock !== undefined"> · {{ t('mappings.stock', { count: row.internal.stock }) }}</span>
                                            <span v-if="row.internal.status"> · {{ row.internal.status }}</span>
                                        </div>
                                    </template>
                                    <span v-else class="woocommerce-faint">{{ t('mappings.none') }}</span>
                                </td>
                                <td>
                                    <div class="woocommerce-row">
                                        <Badge :variant="mappingVariant(row.status)">{{ t(`statuses.${row.status}`) }}</Badge>
                                    </div>
                                    <div v-if="row.conflict" class="woocommerce-error">{{ row.conflict }}</div>
                                    <div v-if="row.synced_at" class="woocommerce-faint">{{ ago(row.synced_at) }}</div>
                                </td>
                                <td v-if="canManage">
                                    <div v-if="row.entity === 'product'" class="woocommerce-row">
                                        <Button v-if="row.status === 'suggested'" size="xs" @click="run(row, 'confirm')">{{ t('mappings.confirm') }}</Button>
                                        <form class="woocommerce-row" @submit.prevent="link(row)">
                                            <label class="woocommerce-visually-hidden" :for="`woocommerce-sku-${row.id}`">{{ t('mappings.linkBySku') }}</label>
                                            <input :id="`woocommerce-sku-${row.id}`" v-model="skus[row.id]" class="woocommerce-input woocommerce-input--compact" :placeholder="t('mappings.linkBySku')" />
                                            <Button type="submit" size="xs" variant="secondary">{{ t('mappings.link') }}</Button>
                                        </form>
                                        <Button v-if="row.status !== 'ignored'" size="xs" variant="ghost" @click="run(row, 'ignore')">{{ t('mappings.ignore') }}</Button>
                                        <Button size="xs" variant="ghost" @click="run(row, 'reset')">{{ t('mappings.reset') }}</Button>
                                        <Button v-if="row.status === 'mapped'" size="xs" variant="ghost" @click="run(row, 'resync')">{{ t('mappings.resync') }}</Button>
                                    </div>
                                    <div v-else class="woocommerce-row">
                                        <Button size="xs" variant="secondary" @click="run(row, 'resync')">{{ t('mappings.resync') }}</Button>
                                    </div>
                                    <p v-if="errors[row.id]" class="woocommerce-error">{{ errors[row.id] }}</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="woocommerce-empty">{{ t('mappings.empty') }}</p>
                </div>

                <div v-if="totalPages() > 1" class="woocommerce-row">
                    <Button size="sm" variant="secondary" :disabled="pagination.page <= 1" @click="go({ page: pagination.page - 1 })">{{ t('mappings.previous') }}</Button>
                    <span class="woocommerce-muted">{{ t('mappings.page', { page: pagination.page, pages: totalPages() }) }}</span>
                    <Button size="sm" variant="secondary" :disabled="pagination.page >= totalPages()" @click="go({ page: pagination.page + 1 })">{{ t('mappings.next') }}</Button>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
