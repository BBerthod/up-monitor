<script setup lang="ts">
import { Halos, ReliefTopo } from '../../theme/src/vue'

// Topographic relief and halos behind a full page (guest, landing and status
// pages): the same background the design system shell draws, with Up's calmer
// ten particles. App pages get it from CoqueRadiank.
</script>

<template>
    <div class="rk-fond" aria-hidden="true">
        <Halos />
        <ReliefTopo :particules="10" />
    </div>
</template>
