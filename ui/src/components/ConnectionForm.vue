<script setup>
// Connect a store, or change a connected store's settings. Credentials are
// write-only: the page never receives them, and blank fields keep them.
import { t } from '../i18n.js';

const { useForm } = window.Inventoros.Inertia;
const { PrimaryButton, SecondaryButton } = window.Inventoros.ui;

const props = defineProps({
    action: { type: String, required: true },
    connection: { type: Object, default: null },
    defaults: { type: Object, default: () => ({}) },
    warehouses: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => ['pending', 'processing', 'on-hold', 'completed'] },
});

const emit = defineEmits(['done']);

const settings = props.connection?.settings ?? props.defaults;
const today = new Date().toISOString().slice(0, 10);
const editing = props.connection !== null;
const prefix = editing ? `woocommerce-conn-${props.connection.id}` : 'woocommerce-new';

const form = useForm({
    name: props.connection?.name ?? '',
    store_url: props.connection?.store_url ?? '',
    consumer_key: '',
    consumer_secret: '',
    webhook_secret: '',
    stock_source: settings.stock_source ?? 'inventoros',
    product_source: settings.product_source ?? 'woocommerce',
    stock_warehouses: [...(settings.stock_warehouses ?? [])],
    order_warehouse_id: settings.order_warehouse_id ?? '',
    import_orders: settings.import_orders ?? true,
    import_statuses: [...(settings.import_statuses ?? ['processing', 'on-hold', 'completed'])],
    orders_since: settings.orders_since ?? today,
    query_string_auth: settings.query_string_auth ?? false,
});

const orderWarehouses = () =>
    form.stock_warehouses.length ? props.warehouses.filter((warehouse) => form.stock_warehouses.includes(warehouse.id)) : props.warehouses;

const submit = () => {
    form.transform((data) => ({ ...data, order_warehouse_id: data.order_warehouse_id === '' ? null : data.order_warehouse_id })).post(props.action, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('consumer_key', 'consumer_secret', 'webhook_secret');
            emit('done');
        },
    });
};
</script>

<template>
    <form class="woocommerce-form" @submit.prevent="submit">
        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-name`">{{ t('form.name') }}</label>
            <input :id="`${prefix}-name`" v-model="form.name" class="woocommerce-input" type="text" maxlength="120" required :placeholder="t('form.namePlaceholder')" />
            <p v-if="form.errors.name" class="woocommerce-error">{{ form.errors.name }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-url`">{{ t('form.storeUrl') }}</label>
            <input
                :id="`${prefix}-url`"
                v-model="form.store_url"
                class="woocommerce-input"
                type="text"
                inputmode="url"
                autocomplete="off"
                spellcheck="false"
                placeholder="https://shop.example.com"
                :disabled="editing"
                :required="!editing"
            />
            <p class="woocommerce-faint">{{ t('form.storeUrlHint') }}</p>
            <p v-if="form.errors.store_url" class="woocommerce-error">{{ form.errors.store_url }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-key`">{{ t('form.consumerKey') }}</label>
            <input :id="`${prefix}-key`" v-model="form.consumer_key" class="woocommerce-input" type="password" autocomplete="new-password" spellcheck="false" placeholder="ck_..." :required="!editing" />
            <p class="woocommerce-faint">{{ editing ? t('form.keepSecret') : t('form.consumerKeyHint') }}</p>
            <p v-if="form.errors.consumer_key" class="woocommerce-error">{{ form.errors.consumer_key }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-secret`">{{ t('form.consumerSecret') }}</label>
            <input :id="`${prefix}-secret`" v-model="form.consumer_secret" class="woocommerce-input" type="password" autocomplete="new-password" spellcheck="false" placeholder="cs_..." :required="!editing" />
            <p class="woocommerce-faint">{{ editing ? t('form.keepSecret') : t('form.consumerSecretHint') }}</p>
            <p v-if="form.errors.consumer_secret" class="woocommerce-error">{{ form.errors.consumer_secret }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-webhook`">{{ t('form.webhookSecret') }}</label>
            <input :id="`${prefix}-webhook`" v-model="form.webhook_secret" class="woocommerce-input" type="password" autocomplete="new-password" spellcheck="false" />
            <p class="woocommerce-faint">{{ editing ? t('form.keepSecret') : t('form.webhookSecretHint') }}</p>
            <p v-if="form.errors.webhook_secret" class="woocommerce-error">{{ form.errors.webhook_secret }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-check">
                <input v-model="form.query_string_auth" type="checkbox" />
                {{ t('form.queryStringAuth') }}
            </label>
            <p class="woocommerce-faint">{{ t('form.queryStringAuthHint') }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-stock`">{{ t('form.stockSource') }}</label>
            <select :id="`${prefix}-stock`" v-model="form.stock_source" class="woocommerce-select">
                <option value="inventoros">{{ t('form.stockInventoros') }}</option>
                <option value="woocommerce">{{ t('form.stockWooCommerce') }}</option>
            </select>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-products`">{{ t('form.productSource') }}</label>
            <select :id="`${prefix}-products`" v-model="form.product_source" class="woocommerce-select">
                <option value="woocommerce">{{ t('form.productWooCommerce') }}</option>
                <option value="inventoros">{{ t('form.productInventoros') }}</option>
            </select>
        </div>

        <fieldset class="woocommerce-field woocommerce-fieldset">
            <legend class="woocommerce-label">{{ t('form.stockWarehouses') }}</legend>
            <p class="woocommerce-faint">{{ t('form.stockWarehousesHint') }}</p>
            <div class="woocommerce-row">
                <label v-for="warehouse in warehouses" :key="warehouse.id" class="woocommerce-check">
                    <input v-model="form.stock_warehouses" type="checkbox" :value="warehouse.id" />
                    {{ warehouse.name }}
                </label>
            </div>
            <p v-if="!form.stock_warehouses.length" class="woocommerce-faint">{{ t('form.allWarehouses') }}</p>
            <p v-if="form.errors.stock_warehouses" class="woocommerce-error">{{ form.errors.stock_warehouses }}</p>
        </fieldset>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-order-wh`">{{ t('form.orderWarehouse') }}</label>
            <select :id="`${prefix}-order-wh`" v-model="form.order_warehouse_id" class="woocommerce-select">
                <option value="">{{ t('form.orderWarehouseDefault') }}</option>
                <option v-for="warehouse in orderWarehouses()" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
            </select>
            <p v-if="form.errors.order_warehouse_id" class="woocommerce-error">{{ form.errors.order_warehouse_id }}</p>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-check">
                <input v-model="form.import_orders" type="checkbox" />
                {{ t('form.importOrders') }}
            </label>
            <fieldset class="woocommerce-fieldset" :disabled="!form.import_orders">
                <legend class="woocommerce-faint">{{ t('form.importStatuses') }}</legend>
                <div class="woocommerce-row">
                    <label v-for="status in statuses" :key="status" class="woocommerce-check">
                        <input v-model="form.import_statuses" type="checkbox" :value="status" />
                        {{ t(`orderStatuses.${status}`) }}
                    </label>
                </div>
            </fieldset>
        </div>

        <div class="woocommerce-field">
            <label class="woocommerce-label" :for="`${prefix}-since`">{{ t('form.ordersSince') }}</label>
            <input :id="`${prefix}-since`" v-model="form.orders_since" class="woocommerce-input" type="date" :disabled="!form.import_orders" />
            <p v-if="form.errors.orders_since" class="woocommerce-error">{{ form.errors.orders_since }}</p>
        </div>

        <div class="woocommerce-field woocommerce-field--wide">
            <div class="woocommerce-row">
                <PrimaryButton type="submit" :disabled="form.processing">{{ editing ? t('form.save') : t('form.saveAndTest') }}</PrimaryButton>
                <SecondaryButton type="button" @click="emit('done')">{{ t('form.cancel') }}</SecondaryButton>
            </div>
        </div>
    </form>
</template>
