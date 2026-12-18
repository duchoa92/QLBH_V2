<script setup>
import { useFloatingActionsSource } from '@/Stores/floatingActions'

defineProps({
    title: {
        type: String,
        required: true,
    },
    description: {
        type: String,
        default: '',
    },
})

// Nút hành động của trang được gom vào nút nổi (FloatingActions); không có nút nổi thì vẽ tại chỗ.
const { floated } = useFloatingActionsSource('actions')

// Không có mô tả/nút hành động thì không render gì (tránh thẻ rỗng làm phát sinh khoảng cách space-y thừa).
</script>

<template>
    <div v-if="description" class="flex flex-wrap items-center justify-between gap-2">
        <div class="min-w-0">
            <p class="mt-0.5 text-xs text-slate-500">{{ description }}</p>
        </div>
    </div>

    <div v-if="$slots.actions && !floated" class="flex flex-wrap items-center gap-2">
        <slot name="actions" />
    </div>
</template>
