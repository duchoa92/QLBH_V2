<script setup>
import { useFloatingActionsSource } from '@/Stores/floatingActions'

// Các nút chức năng đặt tự do trong trang: được gom vào nút nổi (FloatingActions);
// không có nút nổi thì hiện ngay tại chỗ dưới dạng một hàng nút gọn.
const { floated } = useFloatingActionsSource('default')
</script>

<template>
    <div v-if="!floated" class="flex flex-wrap items-center gap-2">
        <slot />
    </div>
</template>
