<script setup lang="ts">
import type { ButtonVariants } from '../../ui';
import type { VbenButtonProps } from './button';

import { computed, useSlots } from 'vue';

import { cn } from '@vben-core/shared/utils';

import { VbenTooltip } from '../tooltip';
import VbenButton from './button.vue';

interface Props extends VbenButtonProps {
  class?: any;
  disabled?: boolean;
  onClick?: ((e?: MouseEvent) => void)[] | ((e?: MouseEvent) => void);
  /** 无障碍标签：根节点可能是 Tooltip/Popover，默认属性透传不会落到内部 button，需显式转发 */
  ariaLabel?: string;
  tooltip?: string;
  tooltipDelayDuration?: number;
  tooltipSide?: 'bottom' | 'left' | 'right' | 'top';
  type?: 'button' | 'reset' | 'submit';
  variant?: ButtonVariants['variant'];
}

const props = withDefaults(defineProps<Props>(), {
  ariaLabel: undefined,
  disabled: false,
  onClick: () => {},
  tooltipDelayDuration: 200,
  tooltipSide: 'bottom',
  variant: 'ghost',
});

const slots = useSlots();

const showTooltip = computed(() => !!slots.tooltip || !!props.tooltip);

function handleClick(e: MouseEvent) {
  if (Array.isArray(props.onClick)) {
    for (const fn of props.onClick) {
      fn?.(e);
    }
  } else {
    props.onClick?.(e);
  }
}
</script>

<template>
  <VbenButton
    v-if="!showTooltip"
    :aria-label="ariaLabel"
    :class="cn('rounded-full', props.class)"
    :disabled="disabled"
    :type="type"
    :variant="variant"
    size="icon"
    @click="handleClick"
  >
    <slot></slot>
  </VbenButton>

  <VbenTooltip
    v-else
    :delay-duration="tooltipDelayDuration"
    :side="tooltipSide"
  >
    <template #trigger>
      <VbenButton
        :aria-label="ariaLabel"
        :class="cn('rounded-full', props.class)"
        :disabled="disabled"
        :type="type"
        :variant="variant"
        size="icon"
        @click="handleClick"
      >
        <slot></slot>
      </VbenButton>
    </template>
    <slot v-if="slots.tooltip" name="tooltip"> </slot>
    <template v-else>
      {{ tooltip }}
    </template>
  </VbenTooltip>
</template>
