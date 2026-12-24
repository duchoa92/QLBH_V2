<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { enterPosImmersive, leavePosImmersive } from '@/utils/pos'
import { ArrowLeft, ArrowRight, ClipboardList, ShoppingCart, Wallet, X, Store } from 'lucide-vue-next'
import OfflineStatus from '@/Components/OfflineStatus.vue'

const emit = defineEmits(['close', 'manage-shift', 'show-shift-history', 'checkout'])
const props = defineProps({
  cartCount: { type: Number, default: 0 },
  grandTotal: { type: Number, default: 0 },
  shift: { type: Object, default: null },
  openingCountEnabled: { type: Boolean, default: true },
  checkoutLoading: { type: Boolean, default: false },
})
const mobilePanel = ref('products')
const cartButton = ref(null)
const cartIcon = ref(null)
const cartPulse = ref(false)
const cartNeedsAttention = ref(props.cartCount > 0)
let cartPulseTimer = null
const formattedTotal = computed(() => `${Number(props.grandTotal || 0).toLocaleString('vi-VN')} ₫`)
watch(() => props.cartCount, (count, previousCount) => {
  if (count > previousCount && mobilePanel.value !== 'cart') cartNeedsAttention.value = true
})
watch(mobilePanel, panel => {
  if (panel === 'cart') cartNeedsAttention.value = false
})

const showCart = () => {
  mobilePanel.value = 'cart'
  cartNeedsAttention.value = false
}

const pulseCartButton = () => {
  cartPulse.value = true
  window.clearTimeout(cartPulseTimer)
  cartPulseTimer = window.setTimeout(() => {
    cartPulse.value = false
  }, 700)
}
const compactMoney = amount => {
  const value = Number(amount || 0)
  if (value >= 1_000_000) return `${Number((value / 1_000_000).toFixed(1))}tr`
  if (value >= 1_000) return `${Math.round(value / 1_000)}k`
  return value.toLocaleString('vi-VN')
}

// Ảnh sản phẩm bay theo đường vòng cung vào biểu tượng giỏ hàng, tới nơi thì giỏ nảy lên.
const animateProductToCart = (originRect, productName = 'Sản phẩm', imageUrl = null) => {
  if (window.matchMedia('(min-width: 1024px)').matches) return

  const targetRect = (cartIcon.value || cartButton.value)?.getBoundingClientRect()
  if (!targetRect) return

  const size = 72
  // Thêm bằng máy quét / gõ mã thì không có thẻ sản phẩm để xuất phát: bay từ giữa màn hình.
  const origin = originRect || { left: window.innerWidth / 2, top: window.innerHeight / 3, width: 0, height: 0 }
  const startX = origin.left + origin.width / 2 - size / 2
  const startY = origin.top + origin.height / 2 - size / 2
  const dx = targetRect.left + targetRect.width / 2 - size / 2 - startX
  const dy = targetRect.top + targetRect.height / 2 - size / 2 - startY

  const flyer = document.createElement('div')
  flyer.className = 'pointer-events-none fixed z-[10060] flex items-center justify-center overflow-hidden rounded-full border-4 border-blue-600 bg-white text-xl font-extrabold text-blue-700 shadow-2xl'
  Object.assign(flyer.style, { left: `${startX}px`, top: `${startY}px`, width: `${size}px`, height: `${size}px`, willChange: 'transform, opacity' })
  if (imageUrl) {
    const image = document.createElement('img')
    image.src = imageUrl
    image.alt = productName
    image.className = 'h-full w-full object-cover'
    flyer.appendChild(image)
  } else {
    flyer.textContent = '+1'
  }

  if (typeof flyer.animate !== 'function') {
    pulseCartButton()
    return
  }
  document.body.appendChild(flyer)

  const animation = flyer.animate([
    { transform: 'translate(0, 0) scale(0.6)', opacity: 0.6, offset: 0 },
    { transform: 'translate(0, -16px) scale(1.25)', opacity: 1, offset: 0.2 },
    { transform: `translate(${dx * 0.55}px, ${Math.min(dy * 0.15, -40)}px) scale(1)`, opacity: 1, offset: 0.55 },
    { transform: `translate(${dx}px, ${dy}px) scale(0.3)`, opacity: 0.9, offset: 1 },
  ], { duration: 900, easing: 'cubic-bezier(0.45, 0.05, 0.4, 1)', fill: 'forwards' })
  animation.onfinish = () => {
    flyer.remove()
    pulseCartButton()
  }
  window.setTimeout(() => flyer.remove(), 1300)
}

defineExpose({ animateProductToCart })
onMounted(enterPosImmersive)
onBeforeUnmount(() => {
  window.clearTimeout(cartPulseTimer)
  leavePosImmersive()
})
</script>

<template>
  <!-- Phủ toàn màn hình, nằm trên menu/sidebar của trang quản trị -->
  <div class="pos-root app-safe-top fixed inset-0 z-40 flex flex-col overflow-hidden bg-slate-100">

    <!-- Thanh trên cùng: tiêu đề + nút đóng -->
    <header class="relative flex h-12 shrink-0 items-center gap-2 border-b border-slate-200 bg-white px-2 shadow-sm sm:justify-between sm:px-3">
      <div class="flex shrink-0 items-center gap-2 text-sm font-extrabold text-slate-800">
        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-blue-600 text-white shadow-sm">
          <Store class="h-4 w-4" />
        </span>
        <span class="hidden sm:inline">POS bán hàng</span>
      </div>

      <!-- Cụm giữa: căn giữa thanh trên cùng (từ màn hình lớn), nằm giữa logo và nút đóng ở màn hình nhỏ -->
      <div class="flex min-w-0 flex-1 items-center justify-center gap-2 lg:absolute lg:left-1/2 lg:top-1/2 lg:w-auto lg:flex-none lg:-translate-x-1/2 lg:-translate-y-1/2">
        <button v-if="openingCountEnabled || shift" type="button" class="min-w-0 flex-1 truncate rounded-lg bg-blue-600 px-2 py-1.5 text-[11px] font-bold text-white shadow-sm transition hover:bg-blue-700 active:scale-[0.98] sm:flex-none sm:px-3 sm:text-xs" @click="emit('manage-shift')">
          <span class="sm:hidden">{{ shift ? `Tiền ${compactMoney(shift.expected_cash)} · Nợ ${compactMoney(shift.customer_debt_amount)}` : 'Mở ca làm' }}</span>
          <span class="hidden sm:inline">{{ shift ? `Tiền mặt ${Number(shift.expected_cash).toLocaleString('vi-VN')} ₫ · Nợ khách ${Number(shift.customer_debt_amount).toLocaleString('vi-VN')} ₫` : 'Mở ca làm' }}</span>
        </button>

        <button v-if="openingCountEnabled" type="button" aria-label="Lịch sử kiểm kê" title="Lịch sử kiểm kê" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-slate-50 sm:h-8 sm:w-8 text-slate-700 transition hover:border-blue-200 hover:bg-blue-50 hover:text-blue-700 sm:h-auto sm:w-auto sm:gap-1.5 sm:px-2.5 sm:py-1.5 sm:text-xs sm:font-bold" @click="emit('show-shift-history')">
          <ClipboardList class="h-4 w-4 sm:h-3.5 sm:w-3.5" />
          <span class="hidden sm:inline">Lịch sử kiểm kê</span>
        </button>
      </div>

      <div class="relative ml-auto flex shrink-0 items-center gap-2 pr-11 sm:static sm:pr-0">
        <OfflineStatus />
        <button
          type="button"
          title="Đóng POS (dữ liệu đang làm được lưu lại)"
          class="absolute right-0 top-1/2 flex h-10 w-10 -translate-y-1/2 shrink-0 sm:h-8 sm:w-8 items-center justify-center rounded-lg border border-transparent text-slate-500 transition hover:border-rose-100 hover:bg-rose-50 hover:text-rose-600 active:scale-90 sm:static sm:translate-y-0"
          @click="emit('close')"
        >
          <X class="h-5 w-5" />
        </button>
      </div>
    </header>

    <!-- Nội dung POS -->
    <div class="min-h-0 flex-1 overflow-hidden">
      <div class="flex h-full min-h-0 flex-col lg:flex-row">

        <div :class="mobilePanel === 'products' ? 'flex' : 'hidden'" class="min-h-0 w-full flex-1 flex-col px-1 pb-2 lg:flex lg:flex-none lg:w-[65%]">
          <slot name="main" />
        </div>

        <div :class="mobilePanel === 'cart' ? 'flex' : 'hidden'" class="min-h-0 w-full flex-1 flex-col px-1 pb-0 lg:flex lg:flex-none lg:w-[35%]">
          <slot name="sidebar" />
        </div>

      </div>
    </div>

    <nav class="pos-mobile-nav flex min-h-[calc(3.5rem+env(safe-area-inset-bottom,0px))] shrink-0 items-stretch gap-2 border-t border-slate-200 bg-white px-2 pt-1 pb-[max(0.25rem,env(safe-area-inset-bottom))] shadow-[0_-4px_12px_rgba(15,23,42,0.06)] lg:hidden" aria-label="Chuyển khu vực POS">
      <!-- Đang ở giỏ hàng: nút quay lại chọn sản phẩm + nút Thanh toán -->
      <template v-if="mobilePanel === 'cart'">
        <button
          type="button"
          class="flex w-14 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-slate-50 text-slate-700 transition active:scale-[0.97] hover:bg-slate-100"
          aria-label="Quay lại chọn sản phẩm"
          title="Quay lại chọn sản phẩm"
          @click="mobilePanel = 'products'"
        >
          <ArrowLeft class="h-5 w-5" />
        </button>
        <button
          type="button"
          :disabled="cartCount === 0 || checkoutLoading"
          class="flex min-w-0 flex-1 items-center justify-between gap-1.5 rounded-lg bg-blue-600 px-3 text-xs font-bold text-white shadow-md shadow-blue-200 transition active:scale-[0.98] hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400 disabled:shadow-none"
          @click="emit('checkout')"
        >
          <span class="flex min-w-0 items-center gap-1.5 uppercase tracking-wide">
            <Wallet class="h-4 w-4 shrink-0" />
            <span class="truncate">Thanh toán</span>
          </span>
          <span class="shrink-0 rounded-md border border-white/30 bg-white/15 px-2 py-0.5 text-[12px] font-extrabold tabular-nums">{{ formattedTotal }}</span>
        </button>
      </template>

      <!-- Đang chọn sản phẩm: giỏ hàng | tổng tiền ở giữa | tiếp tục. Chỉ sáng màu khi giỏ có hàng. -->
      <button
        v-else
        ref="cartButton"
        type="button"
        class="grid min-w-0 flex-1 grid-cols-[1fr_auto_1fr] items-center gap-2 rounded-lg px-3 text-xs font-bold transition active:scale-[0.98]"
        :class="[
          cartCount > 0 ? 'bg-blue-600 text-white shadow-md shadow-blue-200 hover:bg-blue-700' : 'bg-slate-200 text-slate-400',
          cartPulse ? 'pos-cart-button-hit ring-4 ring-amber-300' : '',
        ]"
        :aria-label="`Tiếp tục tới giỏ hàng, ${cartCount} sản phẩm, tổng ${formattedTotal}`"
        @click="showCart"
      >
        <span ref="cartIcon" class="relative flex w-fit items-center justify-self-start">
          <ShoppingCart class="h-6 w-6" />
          <span
            v-if="cartCount > 0"
            class="absolute -right-2.5 -top-2.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-extrabold leading-none text-white shadow-sm ring-2 ring-white"
            :class="cartNeedsAttention ? 'pos-cart-badge-pulse' : ''"
          >
            {{ cartCount }}
          </span>
        </span>
        <span class="whitespace-nowrap text-base font-extrabold tabular-nums">{{ formattedTotal }}</span>
        <span class="flex items-center gap-1 justify-self-end uppercase tracking-wide">
          <span>Tiếp tục</span>
          <ArrowRight class="h-4 w-4" />
        </span>
      </button>
    </nav>

  </div>
</template>

<style scoped>
@keyframes pos-cart-badge-attention {
  0%, 100% { opacity: 1; transform: scale(1); box-shadow: 0 1px 2px rgb(15 23 42 / 0.12), 0 0 0 2px rgb(255 228 230); }
  50% { opacity: 0.78; transform: scale(1.1); box-shadow: 0 0 0 3px rgb(251 113 133 / 0.18); }
}

@keyframes pos-cart-hit {
  0%, 100% { transform: scale(1); }
  30% { transform: scale(1.07); }
  60% { transform: scale(0.97); }
}

.pos-cart-button-hit {
  animation: pos-cart-hit 0.6s ease-out;
}

.pos-cart-badge-pulse {
  animation: pos-cart-badge-attention 1.25s ease-in-out infinite;
}
</style>
