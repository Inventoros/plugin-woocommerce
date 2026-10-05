<script setup>
// Connected stores: health, settings, syncs, and connecting a new store.
import { ref } from 'vue';
import { t } from '../i18n.js';
import { action, ago, post, stateVariant, when } from '../lib/shared.js';
import WooCommerceNav from '../components/WooCommerceNav.vue';
import ConnectionForm from '../components/ConnectionForm.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link },
    ui: { PageHeader, Card, StatTile, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'WooCommerce' },
    connections: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    apiPath: { type: String, default: '/wp-json/wc/v3' },
    defaults: { type: Object, default: () => ({}) },
    importableStatuses: { type: Array, default: () => [] },
    warehouses: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const adding = ref(props.connections.length === 0);
const editing = ref(null);

const resources = ['products', 'inventory', 'orders'];

const sync = (connection, resource, mode = 'manual') => post(action(props.urls, `connections/${connection.id}/sync`), { resource, mode });
const test = (connection) => post(action(props.urls, `connections/${connection.id}/test`));
const resume = (connection) => post(action(props.urls, `connections/${connection.id}/resume`));
const disconnect = (connection) => {
    if (window.confirm(t('connection.confirmDisconnect', { name: connection.name }))) {
        post(action(props.urls, `connections/${connection.id}/delete`), {}, { preserveState: false });
    }
};
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="woocommerce-page">
            <PageHeader :title="t('overview.title')" :description="t('overview.description')">
                <template #actions>
                    <Button v-if="canManage && connections.length && !adding" variant="default" @click="adding = true">{{ t('overview.connectAnother') }}</Button>
                </template>
            </PageHeader>

            <WooCommerceNav :urls="urls" current="overview" />

            <Card v-if="adding && canManage">
                <div class="woocommerce-page">
                    <div>
                        <h2 class="woocommerce-title">{{ t('overview.connect') }}</h2>
                        <p class="woocommerce-muted">{{ t('overview.setupHint') }}</p>
                    </div>
                    <ConnectionForm :action="urls.connections" :defaults="defaults" :warehouses="warehouses" :statuses="importableStatuses" @done="adding = false" />
                </div>
            </Card>

            <Card v-if="!connections.length && !adding">
                <p class="woocommerce-empty">{{ canManage ? t('overview.empty') : t('overview.emptyReadOnly') }}</p>
            </Card>

            <Card v-for="connection in connections" :key="connection.id">
                <div class="woocommerce-page">
                    <div class="woocommerce-spread">
                        <div>
                            <div class="woocommerce-row">
                                <h2 class="woocommerce-title">{{ connection.name }}</h2>
                                <Badge :variant="stateVariant(connection.health.state)" dot>{{ t(`states.${connection.health.state}`) }}</Badge>
                            </div>
                            <p class="woocommerce-muted">
                                <span class="woocommerce-mono">{{ connection.store_url }}</span>
                                <span v-if="connection.currency"> · {{ connection.currency }}</span>
                            </p>
                            <p class="woocommerce-faint">
                                {{ t('overview.api', { path: apiPath }) }}
                                <span v-if="connection.wc_version"> · {{ t('overview.versions', { wc: connection.wc_version, wp: connection.wp_version || '?' }) }}</span>
                                <span v-if="connection.last_tested_at"> · {{ t('connection.lastTested', { time: ago(connection.last_tested_at) }) }}</span>
                            </p>
                        </div>
                        <div v-if="canManage" class="woocommerce-row">
                            <Button variant="secondary" size="sm" @click="test(connection)">{{ t('connection.test') }}</Button>
                            <Button variant="secondary" size="sm" @click="editing = editing === connection.id ? null : connection.id">{{ t('connection.edit') }}</Button>
                            <Button variant="ghost" size="sm" @click="disconnect(connection)">{{ t('connection.disconnect') }}</Button>
                        </div>
                    </div>

                    <div class="woocommerce-tiles">
                        <StatTile
                            :label="t('health.lastSync')"
                            :value="connection.health.last_sync_at ? ago(connection.health.last_sync_at) : t('health.never')"
                            :hint="connection.health.last_sync_status ? t(`runStatus.${connection.health.last_sync_status}`) : null"
                        />
                        <StatTile
                            :label="t('health.queue')"
                            :value="connection.health.queue_depth"
                            :hint="t('health.queueHint', connection.health.queue)"
                        />
                        <StatTile
                            :label="t('health.errorRate')"
                            :value="`${connection.health.error_rate}%`"
                            :hint="t('health.errorRateHint', { failed: connection.health.failed_runs_24h, total: connection.health.runs_24h })"
                        />
                        <StatTile :label="t('health.failed')" :value="connection.health.open_dead_letters" :hint="t('health.failedHint')" />
                    </div>

                    <div v-if="connection.health.paused_until" class="woocommerce-notice woocommerce-spread">
                        <span>{{ t('connection.pausedUntil', { time: when(connection.health.paused_until) }) }}</span>
                        <Button v-if="canManage" size="sm" variant="secondary" @click="resume(connection)">{{ t('connection.resume') }}</Button>
                    </div>

                    <div v-if="connection.health.last_error && connection.health.state !== 'healthy'" class="woocommerce-notice woocommerce-notice--danger">
                        <strong>{{ t('connection.lastError') }}:</strong> {{ connection.health.last_error }}
                    </div>

                    <div class="woocommerce-form">
                        <div class="woocommerce-field">
                            <span class="woocommerce-label">{{ t('connection.webhookUrl') }}</span>
                            <span class="woocommerce-mono">{{ connection.webhook_url }}</span>
                            <span class="woocommerce-faint">{{ connection.webhooks_registered_at ? t('connection.webhooksRegistered', { count: connection.webhook_count, time: ago(connection.webhooks_registered_at) }) : (connection.webhook_url_public ? t('connection.webhooksMissing') : t('connection.webhooksNotPublic')) }}</span>
                        </div>
                        <div class="woocommerce-field">
                            <span class="woocommerce-label">{{ t('connection.credentials') }}</span>
                            <span>{{ connection.has_consumer_key && connection.has_consumer_secret && connection.has_webhook_secret ? t('connection.credentialsSet') : t('connection.credentialsMissing') }}</span>
                            <span class="woocommerce-faint">{{ connection.settings.stock_warehouses.length ? t('connection.stockScope', { warehouses: warehouses.filter((w) => connection.settings.stock_warehouses.includes(w.id)).map((w) => w.name).join(', ') }) : t('connection.stockScopeAll') }}</span>
                        </div>
                    </div>

                    <div v-if="canManage" class="woocommerce-field">
                        <span class="woocommerce-label">{{ t('connection.sync') }}</span>
                        <div class="woocommerce-row">
                            <Button size="sm" :disabled="connection.health.state !== 'healthy' && connection.health.state !== 'degraded'" @click="sync(connection, 'all', 'initial')">{{ t('connection.initialSync') }}</Button>
                            <Button
                                v-for="resource in resources"
                                :key="resource"
                                size="sm"
                                variant="outline"
                                :disabled="connection.health.state !== 'healthy' && connection.health.state !== 'degraded'"
                                @click="sync(connection, resource)"
                            >
                                {{ t('connection.resync', { resource: t(`resources.${resource}`) }) }}
                            </Button>
                            <Link class="woocommerce-link woocommerce-muted" :href="`${urls.mappings}?connection=${connection.id}`">{{ t('nav.mappings') }}</Link>
                            <Link class="woocommerce-link woocommerce-muted" :href="`${urls.activity}?connection=${connection.id}`">{{ t('nav.activity') }}</Link>
                        </div>
                    </div>

                    <ConnectionForm
                        v-if="editing === connection.id"
                        :action="`${urls.actions}/connections/${connection.id}`"
                        :connection="connection"
                        :warehouses="warehouses"
                        :statuses="importableStatuses"
                        @done="editing = null"
                    />
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
