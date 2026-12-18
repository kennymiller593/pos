<script setup>
import { computed, ref } from 'vue'
import { Link, useForm, usePage } from '@inertiajs/vue3'
import { Building2, Eye, EyeOff, Lock, User } from '@lucide/vue'
import LogoInkaPos from '@/Components/LogoInkaPos.vue'
import PanelMarcaAuth from '@/Components/PanelMarcaAuth.vue'

const props = defineProps({
    token: { type: String, required: true },
    // { email, empresa, logo_url, rol }
    invitacion: { type: Object, required: true },
})

const page = usePage()
const errorFlash = computed(() => page.props.flash?.error ?? null)

const verPassword = ref(false)
const form = useForm({ nombre_completo: '', password: '', password_confirmation: '' })

function enviar() {
    form.post(`/invitacion/${props.token}`, {
        onError: () => form.reset('password', 'password_confirmation'),
    })
}

const claseInput =
    'h-11 w-full rounded-xl border border-stone-300 bg-white pr-4 pl-10 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-900 dark:placeholder-neutral-500'
</script>

<template>
    <div class="marca-acceso flex min-h-screen bg-[#F4F6FA] text-neutral-900 dark:bg-neutral-950 dark:text-neutral-100">
        <PanelMarcaAuth />

        <div class="flex w-full items-center justify-center p-6 lg:w-1/2">
            <div class="w-full max-w-sm">
                <!-- Logo solo móvil -->
                <div class="mb-8 flex justify-center lg:hidden">
                    <LogoInkaPos class="h-11 w-auto" />
                </div>

                <h1 class="text-3xl font-bold tracking-tight">Crea tu cuenta</h1>
                <p class="mt-2 text-neutral-500 dark:text-neutral-400">Te invitaron a trabajar en esta empresa. Solo falta tu nombre y una contraseña.</p>

                <div class="mt-6 flex items-center gap-3 rounded-xl border border-stone-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900" data-invitacion>
                    <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-white text-neutral-400 dark:border-neutral-700 dark:bg-neutral-950">
                        <img v-if="invitacion.logo_url" :src="invitacion.logo_url" alt="" class="size-full object-contain" />
                        <Building2 v-else class="size-5" />
                    </div>
                    <div class="min-w-0">
                        <p class="truncate font-semibold">{{ invitacion.empresa }}</p>
                        <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">{{ invitacion.email }} · {{ invitacion.rol }}</p>
                    </div>
                </div>

                <div v-if="errorFlash" class="mt-4 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-400" data-error>
                    {{ errorFlash }}
                </div>

                <form class="mt-6 space-y-5" @submit.prevent="enviar">
                    <div>
                        <label for="nombre_completo" class="mb-1.5 block text-sm font-medium">Tu nombre</label>
                        <div class="relative">
                            <User class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="nombre_completo" v-model="form.nombre_completo" type="text" autocomplete="name" required autofocus placeholder="María Torres" :class="claseInput" />
                        </div>
                        <p v-if="form.errors.nombre_completo" class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ form.errors.nombre_completo }}</p>
                    </div>

                    <div>
                        <label for="password" class="mb-1.5 block text-sm font-medium">Contraseña</label>
                        <div class="relative">
                            <Lock class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="password" v-model="form.password" :type="verPassword ? 'text' : 'password'" autocomplete="new-password" required placeholder="Mínimo 8 caracteres" :class="[claseInput, 'pr-11']" />
                            <button type="button" class="absolute top-1/2 right-3 -translate-y-1/2 rounded-md p-0.5 text-neutral-400 hover:text-neutral-600 dark:hover:text-neutral-300"
                                :title="verPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'" @click="verPassword = !verPassword">
                                <EyeOff v-if="verPassword" class="size-4" />
                                <Eye v-else class="size-4" />
                            </button>
                        </div>
                        <p v-if="form.errors.password" class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ form.errors.password }}</p>
                    </div>

                    <div>
                        <label for="password2" class="mb-1.5 block text-sm font-medium">Repite la contraseña</label>
                        <div class="relative">
                            <Lock class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="password2" v-model="form.password_confirmation" :type="verPassword ? 'text' : 'password'" autocomplete="new-password" required placeholder="••••••••" :class="claseInput" />
                        </div>
                    </div>

                    <button type="submit" :disabled="form.processing"
                        class="inline-flex h-11 w-full items-center justify-center rounded-xl bg-emerald-600 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                        {{ form.processing ? 'Creando...' : 'Crear mi cuenta y entrar' }}
                    </button>
                </form>

                <p class="mt-6 text-center text-sm text-neutral-500 dark:text-neutral-400">
                    ¿Ya tienes cuenta?
                    <Link href="/login" class="font-medium text-emerald-700 hover:underline dark:text-emerald-400">Ingresa</Link>
                </p>
            </div>
        </div>
    </div>
</template>
