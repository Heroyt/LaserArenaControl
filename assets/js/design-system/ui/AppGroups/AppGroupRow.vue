<script setup lang="ts">
import { langText } from '../../../copy';
import type { GroupMember } from '../gameTypes';
import './AppGroupRow.css';

/** One player of a group: order, tick, name, favourite vest and rating. The whole row ticks. */
defineProps<{ member: GroupMember; position: number; checked: boolean }>();
defineEmits<{ tick: [on: boolean] }>();
</script>

<template>
    <label class="app-group-row">
        <span class="app-group-row__counter" aria-hidden="true">{{ position }}.</span>
        <input type="checkbox" :checked="checked" @change="$emit('tick', ($event.target as HTMLInputElement).checked)" />
        <span class="app-group-row__player">{{ member.name }}</span>
        <span v-if="member.vest !== null" class="app-group-row__vest">
            <span class="visually-hidden">{{ langText('drawers.group.vest', { vest: String(member.vest) }) }}</span>
            <span aria-hidden="true">{{ member.vest }}</span>
            <span class="app-group-row__vest-icon" aria-hidden="true"></span>
        </span>
        <span class="app-group-row__skill">
            <span class="visually-hidden">{{ langText('drawers.group.skill', { skill: String(member.skill) }) }}</span>
            <span aria-hidden="true">{{ member.skill }}</span>
            <i class="fa-solid fa-star" aria-hidden="true"></i>
        </span>
    </label>
</template>
