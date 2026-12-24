<template>
    <div class="flex flex-col h-screen overflow-hidden">
        <MainLayout />

        <div
            class="flex-1 min-h-0 flex flex-col md:flex-row w-full m-4 mx-auto border rounded-xl overflow-hidden shadow-xl bg-white">
            <aside class="w-full md:w-80 md:flex-shrink-0 border-r border-gray-200 flex-col"
                :class="active ? 'hidden md:flex' : 'flex'">
                <div class="p-4 border-b border-gray-100 flex justify-between items-center">
                    <div>
                        <h2 class="text-xl font-bold text-gray-800">{{ $t('Group messages') }}</h2>
                        <a :href="routes.messages" class="text-sm text-blue-600 hover:underline">
                            {{ $t('Direct messages') }}
                        </a>
                    </div>
                    <button type="button" class="rounded-md bg-blue-600 px-3 py-1.5 text-sm font-semibold text-white"
                        @click="showCreate = true">
                        {{ $t('New group') }}
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto">
                    <p v-if="!conversations.length" class="p-4 text-sm text-gray-500">{{ $t('No group messages yet') }}
                    </p>
                    <button v-for="item in conversations" :key="item.id" type="button"
                        class="w-full text-left px-4 py-3 border-b border-gray-100 hover:bg-gray-50"
                        :class="{ 'bg-blue-50': active?.id === item.id }" @click="open(item.id)">
                        <div class="flex justify-between items-center gap-2">
                            <span class="truncate font-medium text-gray-900">{{ title(item) }}</span>
                            <span v-if="item.unread"
                                class="min-w-[1.25rem] rounded-full bg-red-500 px-1.5 text-center text-xs font-bold text-white">
                                {{ item.unread }}
                            </span>
                        </div>
                        <div class="mt-1 flex gap-2 text-xs text-gray-500">
                            <span class="rounded bg-gray-100 px-1.5 font-semibold">{{ $t('Group') }}</span>
                            <span>{{ $t(':count people', { count: item.participants.length }) }}</span>
                            <span class="font-mono">{{ item.from }}</span>
                        </div>
                    </button>
                </div>
            </aside>

            <main class="flex-1 min-w-0 min-h-0 flex-col bg-gray-100" :class="active ? 'flex' : 'hidden md:flex'">
                <template v-if="active">
                    <header class="bg-white border-b border-gray-200 px-4 py-3">
                        <button type="button" class="md:hidden text-sm text-blue-600" @click="close">
                            {{ $t('Back') }}
                        </button>
                        <h3 class="font-bold text-gray-800">{{ title(active) }}</h3>
                        <p class="text-xs text-gray-500">
                            {{ $t('From') }} <span class="font-mono">{{ active.from }}</span>.
                            {{ $t('Everyone in this group sees all numbers and replies:') }}
                            <span class="font-mono">{{ active.participants.join(', ') }}</span>
                        </p>
                    </header>

                    <div ref="thread" class="flex-1 overflow-y-auto p-4 space-y-3">
                        <div v-for="item in messages" :key="item.id" class="flex"
                            :class="item.direction === 'out' ? 'justify-end' : 'justify-start'">
                            <div class="max-w-[80%] rounded-xl px-4 py-2"
                                :class="item.direction === 'out' ? 'bg-blue-600 text-white' : 'bg-white text-gray-800'">
                                <p v-if="item.direction === 'in'" class="text-xs font-mono opacity-70">{{ item.sender }}
                                </p>
                                <p class="whitespace-pre-wrap break-words">{{ item.text }}</p>
                                <p v-if="item.media_count" class="text-xs italic opacity-80">
                                    {{ $t('An attachment was received. Attachments are not shown in groups yet.') }}
                                </p>
                                <p class="mt-1 text-[11px] opacity-70">
                                    {{ time(item.created_at) }}
                                    <template v-if="item.direction === 'out'"> · {{ delivery(item) }}</template>
                                </p>
                            </div>
                        </div>
                    </div>

                    <form class="bg-white border-t border-gray-200 p-3" @submit.prevent="send">
                        <p v-if="sendError" class="mb-2 text-sm text-red-600">{{ sendError }}</p>
                        <div class="flex gap-2">
                            <textarea v-model="draft" rows="2" maxlength="1600"
                                class="flex-1 rounded-md border-gray-300 text-sm"
                                :placeholder="$t('Type a message...')"></textarea>
                            <button type="submit" :disabled="sending"
                                class="rounded-md bg-blue-600 px-4 text-sm font-semibold text-white disabled:opacity-50">
                                {{ $t('Send') }}
                            </button>
                        </div>
                    </form>
                </template>
                <p v-else class="m-auto text-sm text-gray-500">{{ $t('Select a conversation') }}</p>
            </main>
        </div>

        <div v-if="showCreate" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="max-h-full w-full max-w-lg overflow-y-auto rounded-lg bg-white p-6 shadow-2xl">
                <h3 class="mb-4 text-lg font-bold text-gray-900">{{ $t('New group') }}</h3>
                <Vueform :endpoint="false" validate-on="" :float-placeholders="false" :schema="schema"
                    :display-errors="false" @submit="create" />
                <p v-if="createError" class="mt-2 text-sm text-red-600">{{ createError }}</p>
                <div class="mt-4 text-center">
                    <button type="button" class="text-sm text-gray-500" @click="showCreate = false">
                        {{ $t('Cancel') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { trans } from '@i18n';
import MainLayout from '../Layouts/MainLayout.vue';

const props = defineProps({
    routes: { type: Object, required: true },
});

const conversations = ref([]);
const numbers = ref([]);
const active = ref(null);
const messages = ref([]);
const draft = ref('');
const sending = ref(false);
const sendError = ref('');
const showCreate = ref(false);
const createError = ref('');
const thread = ref(null);
let timer = null;
// The conversation the user is looking at; late answers for any other are dropped.
let selected = null;
// Kept until the server answers, so sending the same text again cannot send it twice.
let attempt = null;

const url = (name, id) => props.routes[name].replace(':conversation', id);
const title = (item) => item.label || item.participants.join(', ');
const time = (iso) => (iso ? new Date(iso).toLocaleString([], { dateStyle: 'short', timeStyle: 'short' }) : '');

const delivery = (item) => {
    if (item.status === 'failed') return trans('Not sent');
    if (item.status === 'unconfirmed' || item.status === 'pending') {
        return trans('Not confirmed. It may have been sent, so check before sending again.');
    }

    const count = (status) => item.deliveries.filter((d) => d.status === status).length;
    const delivered = count('delivered');
    const failed = count('failed');
    const parts = [trans(':count of :total delivered', { count: delivered, total: item.deliveries.length })];
    if (failed) parts.push(trans(':count failed', { count: failed }));
    if (count('unknown')) parts.push(trans(':count unknown', { count: count('unknown') }));

    return parts.join(', ');
};

const schema = computed(() => ({
    from: {
        type: 'select',
        label: trans('From'),
        items: numbers.value,
        default: numbers.value[0] ?? null,
        native: false,
        canClear: false,
    },
    participants: {
        type: 'tags',
        label: trans('Mobile numbers (2 to 8)'),
        items: [],
        create: true,
        search: true,
        placeholder: trans('Type a number and press Enter'),
    },
    label: { type: 'text', label: trans('Group name (only your team sees it)') },
    consent_basis: {
        type: 'textarea',
        label: trans('How did these people agree to receive texts from you?'),
    },
    visibility_acknowledged: {
        type: 'checkbox',
        text: trans('I understand every participant will see all the other numbers and replies.'),
    },
    consent_attested: {
        type: 'checkbox',
        text: trans('I confirm each person agreed. My first message will say who we are and that they can reply STOP.'),
    },
    create: { type: 'button', submits: true, buttonLabel: trans('Create group'), full: true },
}));

async function load() {
    const { data } = await axios.get(props.routes.list);
    numbers.value = data.numbers;
    conversations.value = data.conversations;
}

function close() {
    selected = null;
    active.value = null;
}

async function open(id) {
    selected = id;
    const changed = active.value?.id !== id;
    const { data } = await axios.get(url('show', id));
    if (selected !== id) return;
    if (changed) {
        draft.value = '';
        sendError.value = '';
        attempt = null;
    }
    const lastId = data.messages.at(-1)?.id ?? 0;
    const grew = changed || lastId !== messages.value.at(-1)?.id;
    active.value = data.conversation;
    messages.value = data.messages;

    if (grew) {
        await axios.post(url('read', id), { last_id: lastId });
        const item = conversations.value.find((c) => c.id === id);
        if (item) item.unread = 0;
        await nextTick();
        thread.value?.scrollTo({ top: thread.value.scrollHeight });
    }
}

async function send() {
    const text = draft.value.trim();
    if (!text || sending.value) return;

    const id = active.value.id;
    if (attempt?.text !== text || attempt.id !== id) {
        attempt = { id, text, key: crypto.randomUUID() };
    }

    sending.value = true;
    sendError.value = '';
    try {
        await axios.post(url('send', id), { message: text, request_key: attempt.key });
        attempt = null;
        if (selected === id) {
            draft.value = '';
            await open(id);
        }
    } catch (error) {
        if (selected !== id) return;
        const errors = error.response?.data?.errors;
        sendError.value = errors
            ? Object.values(errors)[0][0]
            : trans('Not confirmed. It may have been sent, so check before sending again.');
    } finally {
        sending.value = false;
    }
}

async function create(form$) {
    Object.values(form$.elements$).forEach((element) => element.messageBag?.clear());
    createError.value = '';

    try {
        const { data } = await axios.post(props.routes.store, form$.requestData);
        showCreate.value = false;
        await load();
        await open(data.conversation.id);
    } catch (error) {
        const errors = error.response?.data?.errors;
        if (!errors) {
            createError.value = trans('Could not create the group.');
            return;
        }
        Object.entries(errors).forEach(([field, list]) => {
            const element = form$.el$(field.split('.')[0]);
            if (element) element.messageBag.append(list[0]);
            else createError.value = list[0];
        });
    }
}

const refresh = async () => {
    try {
        await load();
        if (selected) await open(selected);
    } catch (error) {
        console.error('Group messages refresh failed', error.response?.status);
    }
};

onMounted(() => {
    refresh();
    timer = setInterval(refresh, 15000);
});

onBeforeUnmount(() => clearInterval(timer));
</script>
