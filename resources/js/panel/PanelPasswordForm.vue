<script setup lang="ts">
import { computed, ref } from 'vue'
import { notifyMailboxSessionChanged } from '../mailboxSocket'
import PanelIcon from './PanelIcon.vue'
import type { usePanelForm } from './usePanelForm'

const props = defineProps<{ action: string, form: ReturnType<typeof usePanelForm>, admin?: boolean }>()
const { state } = props.form
const saving = computed(() => state.pending && state.action === props.action)
const notice = ref('')

function edited() {
    notice.value = ''
    props.form.edited()
}

async function save(event: SubmitEvent) {
    const element = event.currentTarget as HTMLFormElement
    notice.value = ''
    const result = await props.form.submit<{ message: string }>(event, 'PUT',
        'Пароль мог измениться. Попробуйте войти с новым паролем.')
    if (!result) return
    element.reset()
    notice.value = result.message
    notifyMailboxSessionChanged()
}
</script>

<template>
    <form class="stack-form" :class="{ 'admin-password': admin }" method="post" :action="action" @input="edited" @submit.prevent="save">
        <div>
            <label for="current-password">Текущий пароль</label>
            <span :class="{ 'input-icon': admin }">
                <PanelIcon v-if="admin" name="lock-keyhole" />
                <input id="current-password" type="password" name="current_password" autocomplete="current-password" required
                    :placeholder="admin ? 'Введите пароль' : undefined"
                    :readonly="saving" :aria-invalid="state.fields.current_password ? true : undefined"
                    :aria-describedby="state.fields.current_password ? 'current-password-error' : undefined">
            </span>
            <p v-if="state.fields.current_password" id="current-password-error" class="error" role="alert">Проверьте текущий пароль.</p>
        </div>
        <div class="password-pair">
            <div>
                <label for="new-password">Новый пароль</label>
                <span :class="{ 'input-icon': admin }">
                    <PanelIcon v-if="admin" name="key-round" />
                    <input id="new-password" type="password" name="password" autocomplete="new-password" minlength="12" required
                        :placeholder="admin ? 'От 12 символов' : undefined"
                        :readonly="saving" :aria-invalid="state.fields.password ? true : undefined"
                        :aria-describedby="state.fields.password ? 'password-hint password-error' : 'password-hint'">
                </span>
            </div>
            <p class="hint" id="password-hint">Минимум 12 символов, максимум 72&nbsp;байта.</p>
            <div class="confirmation">
                <label for="confirm-password">Повторите новый пароль</label>
                <span :class="{ 'input-icon': admin }">
                    <PanelIcon v-if="admin" name="shield-check" />
                    <input id="confirm-password" type="password" name="password_confirmation" autocomplete="new-password" required
                        :placeholder="admin ? 'Повторите пароль' : undefined"
                        :readonly="saving" :aria-describedby="state.fields.password ? 'password-error' : undefined">
                </span>
            </div>
            <p v-if="state.fields.password" id="password-error" class="error" role="alert">{{ state.fields.password[0] }}</p>
        </div>
        <p v-if="form.messageFor(action)" class="error" role="alert">{{ state.message }}</p>
        <button class="button primary" type="submit" :disabled="state.pending || form.blocked(action)">
            <PanelIcon v-if="admin" name="key-round" />{{ admin && saving ? 'Сохраняем…' : 'Изменить пароль' }}
        </button>
        <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
    </form>
</template>

<style scoped>
.confirmation { margin-top: .95rem; }
@container (min-width: 27rem) {
    .admin-password .password-pair { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: .95rem; }
    .admin-password .confirmation { grid-area: 1 / 2; margin-top: 0; }
    .admin-password .password-pair p { grid-column: 1 / -1; }
}
</style>
