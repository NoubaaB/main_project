import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, expect } from 'vitest';
import { ref, computed, watch } from 'vue';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '../../../..');

function readProjectFile(relPath) {
  return fs.readFileSync(path.join(ROOT_DIR, relPath), 'utf8');
}

function extractBalancedBlock(source, anchorRegex) {
  const match = anchorRegex.exec(source);
  if (!match) return null;
  const openIdx = source.indexOf('{', match.index);
  if (openIdx === -1) return null;

  let depth = 0;
  for (let i = openIdx; i < source.length; i += 1) {
    const ch = source[i];
    if (ch === '{') depth += 1;
    else if (ch === '}') {
      depth -= 1;
      if (depth === 0) {
        return source.slice(match.index, i + 1);
      }
    }
  }
  return null;
}

describe('AI Assistant FAB Working Badge — Composite-Only 3-Dot Wave Motion', () => {
  const widgetSrc = readProjectFile('resources/js/components/ai/AiAssistantWidget.vue');
  const appScssSrc = readProjectFile('resources/css/app.scss');

  it('replaces static three-dot text/icon with semantic 3-dot wave markup and full working state coverage', () => {
    const fabEndIdx = widgetSrc.indexOf('2. FUTURISTIC GLASS/SURFACE AI DIALOG WINDOW');
    expect(fabEndIdx).toBeGreaterThan(0);
    const fabTemplateBlock = widgetSrc.slice(0, fabEndIdx);

    // Must not render static dots text or static mdi-dots-horizontal icon on the FAB badge
    expect(fabTemplateBlock).not.toContain('•••');
    expect(fabTemplateBlock).not.toContain('mdi-dots-horizontal');

    // Must never use forbidden Vuetify info color/class (CLAUDE.md)
    expect(fabTemplateBlock).not.toMatch(/color\s*=\s*["']info["']/);
    expect(fabTemplateBlock).not.toContain('text-info');

    // Semantic badge slot with 3 wave dots and aria-hidden (bound to latched display state for clean leave transition)
    expect(fabTemplateBlock).toContain('class="ai-fab-badge"');
    expect(fabTemplateBlock).toContain(':color="fabBadgeDisplay.color"');
    expect(fabTemplateBlock).toContain("'ai-fab-badge--working': fabBadgeDisplay.working");
    expect(fabTemplateBlock).toContain('<template #badge>');
    expect(fabTemplateBlock).toContain('v-if="fabBadgeDisplay.working"');
    expect(fabTemplateBlock).toContain('class="ai-fab-wave-dots"');
    expect(fabTemplateBlock).toContain('aria-hidden="true"');
    expect(fabTemplateBlock).toContain('<span v-else>{{ fabBadgeDisplay.count }}</span>');

    const dotMatches = fabTemplateBlock.match(/<span\s+class="ai-fab-wave-dot"\s*\/>/g) || [];
    expect(dotMatches).toHaveLength(3);

    // Accessible labels, robot icon, tooltip & theme propagation stay tied to live isFabWorking / main.is_dark
    expect(fabTemplateBlock).toContain("'v-theme--dark': main.is_dark");
    expect(fabTemplateBlock).toContain("'v-theme--light': !main.is_dark");
    expect(fabTemplateBlock).toContain(':aria-label="isFabWorking ? $t(\'thinking_in_progress\') : undefined"');
    expect(fabTemplateBlock).toContain(':aria-label="fabAriaLabel"');
    expect(fabTemplateBlock).toContain('(fabHovered || isFabWorking)');
    expect(fabTemplateBlock).toContain('<template v-if="isFabWorking">');
    expect(fabTemplateBlock).toContain("$t('ai_open_assistant')");
    expect(fabTemplateBlock).toContain("$t('thinking_in_progress')");

    // isFabWorking computed covers streaming + active background agent states
    expect(widgetSrc).toContain('const isFabWorking = computed(');
    expect(widgetSrc).toContain('store.streaming');
    expect(widgetSrc).toContain('store.voiceTranscribing');
    expect(widgetSrc).toContain('store.switchingModel');
    expect(widgetSrc).toContain('store.imageExtractionAnalyzing');
    expect(widgetSrc).toContain('store.proactiveRunning');
    expect(widgetSrc).toContain('store.proactiveGeneratingReport');
    expect(widgetSrc).toContain('store.mutationExecuting');

    // Latched badge display watcher preserves working/alert visuals through the 140ms leave transition
    expect(widgetSrc).toMatch(/const\s+fabBadgeDisplay\s*=\s*ref\(/);
    expect(widgetSrc).toMatch(
      /watch\(\s*\[\s*showFabBadge\s*,\s*isFabWorking\s*,\s*fabBadgeColor\s*,\s*fabBadgeCount\s*\][\s\S]*?if\s*\(\s*!visible\s*\)\s*return;[\s\S]*?\{\s*immediate:\s*true,\s*flush:\s*'sync'\s*\}/
    );
  });

  it('preserves active badge visuals (working 3-dot pill or alert badge) synchronously when showFabBadge transitions true -> false', () => {
    const streaming = ref(false);
    const critical = ref(0);
    const unread = ref(0);
    const triggers = ref(0);

    const isFabWorking = computed(() => Boolean(streaming.value));
    const showFabBadge = computed(() => (
      isFabWorking.value || critical.value > 0 || unread.value > 0 || triggers.value > 0
    ));
    const fabBadgeCount = computed(() => {
      const n = Number(critical.value || unread.value || triggers.value || 0);
      return n <= 0 ? '' : (n > 99 ? '99+' : String(n));
    });
    const fabBadgeColor = computed(() => {
      if (isFabWorking.value) return 'success';
      if (critical.value > 0) return 'error';
      if (unread.value > 0) return 'amber-darken-2';
      return '#1565C0';
    });

    const fabBadgeDisplay = ref({ working: false, color: 'success', count: '' });
    const stop = watch(
      [showFabBadge, isFabWorking, fabBadgeColor, fabBadgeCount],
      ([visible, working, color, count]) => {
        if (!visible) return;
        fabBadgeDisplay.value = { working, color, count };
      },
      { immediate: true, flush: 'sync' }
    );

    // 1. Working starts -> latches green 3-dot pill
    streaming.value = true;
    expect(showFabBadge.value).toBe(true);
    expect(fabBadgeDisplay.value).toEqual({ working: true, color: 'success', count: '' });

    // 2. Working finishes with 0 alerts -> showFabBadge turns false, latched visuals stay green 3-dot pill during leave
    streaming.value = false;
    expect(showFabBadge.value).toBe(false);
    expect(fabBadgeDisplay.value).toEqual({ working: true, color: 'success', count: '' });

    // 3. Working finishes while unread alerts exist -> switches directly to amber count
    unread.value = 3;
    streaming.value = true;
    expect(fabBadgeDisplay.value).toEqual({ working: true, color: 'success', count: '3' });
    streaming.value = false;
    expect(showFabBadge.value).toBe(true);
    expect(fabBadgeDisplay.value).toEqual({ working: false, color: 'amber-darken-2', count: '3' });

    // 4. Critical alert clears to 0 -> preserves red '1' badge during leave transition instead of flashing blue empty circle
    unread.value = 0;
    critical.value = 1;
    expect(fabBadgeDisplay.value).toEqual({ working: false, color: 'error', count: '1' });
    critical.value = 0;
    expect(showFabBadge.value).toBe(false);
    expect(fabBadgeDisplay.value).toEqual({ working: false, color: 'error', count: '1' });

    stop();
  });

  it('animates only GPU-composited properties (transform and opacity) in @keyframes ai-fab-dot-wave', () => {
    const waveKeyframes = extractBalancedBlock(appScssSrc, /@keyframes\s+ai-fab-dot-wave\b/);
    expect(waveKeyframes, '@keyframes ai-fab-dot-wave must exist in resources/css/app.scss').toBeTruthy();

    // Must animate transform (translateY + scale) and opacity
    expect(waveKeyframes).toMatch(/transform\s*:\s*translateY\([^)]+\)\s*scale\([^)]+\)/);
    expect(waveKeyframes).toMatch(/opacity\s*:/);

    // Must NOT use scale(0) or animate layout/paint properties
    expect(waveKeyframes).not.toMatch(/scale\(\s*0\s*\)/);
    for (const forbiddenProp of [
      /(?:^|[;\s{])top\s*:/m,
      /(?:^|[;\s{])bottom\s*:/m,
      /(?:^|[;\s{])left\s*:/m,
      /(?:^|[;\s{])right\s*:/m,
      /(?:^|[;\s{])margin(?:-[a-z]+)?\s*:/m,
      /(?:^|[;\s{])padding(?:-[a-z]+)?\s*:/m,
      /(?:^|[;\s{])width\s*:/m,
      /(?:^|[;\s{])height\s*:/m,
      /(?:^|[;\s{])box-shadow\s*:/m,
    ]) {
      expect(waveKeyframes).not.toMatch(forbiddenProp);
    }
  });

  it('staggers all 3 wave dots, prevents badge clipping, avoids transition: all, and styles both light & dark themes', () => {
    const badgeBlock = extractBalancedBlock(appScssSrc, /\.ai-fab-badge\s*\{/);
    const dotsBlock = extractBalancedBlock(appScssSrc, /\.ai-fab-wave-dots\s*\{/);
    const dotBlock = extractBalancedBlock(appScssSrc, /\.ai-fab-wave-dot\s*\{/);

    expect(badgeBlock).toBeTruthy();
    expect(dotsBlock).toBeTruthy();
    expect(dotBlock).toBeTruthy();

    // No transition: all anywhere in the FAB badge styles
    expect(badgeBlock).not.toMatch(/transition\s*:\s*all\b/);
    expect(dotBlock).not.toMatch(/transition\s*:\s*all\b/);

    // Non-clipping pill sizing on working badge
    expect(badgeBlock).toContain('overflow: visible');
    expect(badgeBlock).toContain('border-radius: 999px');

    // Dark theme contrast ring overrides exist
    expect(appScssSrc).toContain('.v-theme--dark .ai-fab-badge.ai-fab-badge--working .v-badge__badge');

    // Staggered animation-delay for all 3 dots (0ms, 150ms, 300ms)
    expect(dotBlock).toContain('animation: ai-fab-dot-wave 1.2s');
    expect(dotBlock).toMatch(/&:nth-child\(1\)\s*\{[^}]*animation-delay\s*:\s*0ms/s);
    expect(dotBlock).toMatch(/&:nth-child\(2\)\s*\{[^}]*animation-delay\s*:\s*150ms/s);
    expect(dotBlock).toMatch(/&:nth-child\(3\)\s*\{[^}]*animation-delay\s*:\s*300ms/s);
  });

  it('provides an opacity-only @media (prefers-reduced-motion: reduce) fallback without vertical transform', () => {
    const reducedKeyframes = extractBalancedBlock(appScssSrc, /@keyframes\s+ai-fab-dot-pulse-reduced\b/);
    expect(reducedKeyframes, '@keyframes ai-fab-dot-pulse-reduced must exist').toBeTruthy();
    expect(reducedKeyframes).toMatch(/opacity\s*:/);
    expect(reducedKeyframes).not.toMatch(/transform\s*:/);

    const reducedMediaIdx = appScssSrc.indexOf('@media (prefers-reduced-motion: reduce)');
    expect(reducedMediaIdx).toBeGreaterThan(-1);

    // Inspect the AI reduced-motion media block containing .ai-fab-trigger
    const aiReducedBlock = extractBalancedBlock(
      appScssSrc.slice(appScssSrc.indexOf('.ai-fab-trigger', reducedMediaIdx) - 260),
      /@media\s*\(prefers-reduced-motion:\s*reduce\)/
    );
    expect(aiReducedBlock).toBeTruthy();
    expect(aiReducedBlock).toContain('.ai-fab-wave-dot');
    expect(aiReducedBlock).toContain('ai-fab-dot-pulse-reduced');
    expect(aiReducedBlock).toContain('transform: none !important');
    expect(aiReducedBlock).toContain('.ai-fab-wave-dot:nth-child(1)');
    expect(aiReducedBlock).toContain('.ai-fab-wave-dot:nth-child(2)');
    expect(aiReducedBlock).toContain('.ai-fab-wave-dot:nth-child(3)');
  });
});
