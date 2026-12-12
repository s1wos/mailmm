<script lang="ts">
import {
    Archive, ArrowLeft, ArrowRight, ArrowUpRight, CalendarDays, Check, ChevronDown, CircleHelp, Copy, Download, Globe,
    Inbox, Infinity as InfinityIcon, KeyRound, LayoutDashboard, LockKeyhole, LogOut, Mail, Mails,
    Menu, Paperclip, Pause, Play, Plus, Search, Settings2, ShieldCheck, Timer, TriangleAlert, UserRound,
} from '@lucide/vue'
import { TrashCan } from '../components/folderIcons'

const icons = {
    archive: Archive,
    'arrow-left': ArrowLeft,
    'arrow-right': ArrowRight,
    'arrow-up-right': ArrowUpRight,
    'calendar-days': CalendarDays,
    check: Check,
    'chevron-down': ChevronDown,
    'circle-help': CircleHelp,
    copy: Copy,
    download: Download,
    globe: Globe,
    inbox: Inbox,
    infinity: InfinityIcon,
    'key-round': KeyRound,
    'layout-dashboard': LayoutDashboard,
    'lock-keyhole': LockKeyhole,
    'log-out': LogOut,
    mail: Mail,
    mails: Mails,
    menu: Menu,
    paperclip: Paperclip,
    pause: Pause,
    play: Play,
    plus: Plus,
    search: Search,
    'settings-2': Settings2,
    'shield-check': ShieldCheck,
    timer: Timer,
    trash: TrashCan,
    'triangle-alert': TriangleAlert,
    'user-round': UserRound,
}
</script>

<script setup lang="ts">
defineProps<{ name: keyof typeof icons }>()
</script>

<template>
    <component :is="icons[name]" class="icon" aria-hidden="true" focusable="false" />
</template>
