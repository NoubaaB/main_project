<template>
  <div
    ref="hostRef"
    class="ai-voice-waveform-wrap"
    :class="{
      'ai-voice-waveform-wrap--compact': compact,
      'ai-voice-waveform-wrap--paused': status === 'paused',
      'ai-voice-waveform-wrap--transcribing': status === 'transcribing',
    }"
    role="img"
    :aria-label="ariaLabel"
  >
    <!-- Reduced-Motion Accessible Fallback: calm horizontal RMS meter (150ms updates) -->
    <div v-if="prefersReducedMotion" class="ai-voice-rms-fallback">
      <div class="ai-voice-rms-track">
        <div
          class="ai-voice-rms-fill"
          :class="{
            'ai-voice-rms-fill--paused': status === 'paused',
            'ai-voice-rms-fill--transcribing': status === 'transcribing',
          }"
          :style="reducedMotionFillStyle"
        />
      </div>
    </div>

    <!-- High-Craft 60fps DPR-Scaled Canvas Visualizer (zero per-frame Vue reactivity) -->
    <canvas
      v-else
      ref="canvasRef"
      class="ai-voice-waveform-canvas"
      aria-hidden="true"
    />
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';

const props = defineProps({
  analyserNode: {
    type: Object,
    default: null,
  },
  status: {
    type: String,
    default: 'idle',
  },
  audioLevel: {
    type: Number,
    default: 0,
  },
  isDark: {
    type: Boolean,
    default: false,
  },
  compact: {
    type: Boolean,
    default: false,
  },
  ariaLabel: {
    type: String,
    default: '',
  },
});

const BAR_COUNT = 28;
const HALF_BARS = BAR_COUNT / 2;

const hostRef = ref(null);
const canvasRef = ref(null);
const prefersReducedMotion = ref(false);
const throttledRms = ref(0);

// Non-reactive rendering buffers (zero Vue reactivity inside 60fps rAF loop)
const barLevels = new Float32Array(BAR_COUNT);
let freqData = null;
let timeData = null;
let rafId = null;
let resizeObserver = null;
let reducedMotionMql = null;
let reducedMotionTimer = null;
let canvasCssWidth = 280;
let canvasCssHeight = 52;
let phaseTime = 0;
let lastFrameTs = 0;

const reducedMotionFillStyle = computed(() => {
  if (props.status === 'transcribing') {
    return { transform: 'scaleX(0.65)', opacity: '0.85' };
  }
  if (props.status === 'paused') {
    return { transform: 'scaleX(0.14)', opacity: '0.55' };
  }
  const scale = Math.max(0.08, Math.min(1, throttledRms.value));
  return { transform: `scaleX(${scale.toFixed(3)})`, opacity: '1' };
});

function syncCanvasDimensions() {
  const host = hostRef.value;
  const canvas = canvasRef.value;
  if (!host || !canvas) return;

  const rect = host.getBoundingClientRect();
  const width = Math.max(120, Math.round(rect.width || 280));
  const height = props.compact ? 44 : 52;
  const dpr = Math.min(2.5, typeof window !== 'undefined' ? (window.devicePixelRatio || 1) : 1);

  canvasCssWidth = width;
  canvasCssHeight = height;

  const targetW = Math.round(width * dpr);
  const targetH = Math.round(height * dpr);
  if (canvas.width !== targetW || canvas.height !== targetH) {
    canvas.width = targetW;
    canvas.height = targetH;
  }
  canvas.style.width = `${width}px`;
  canvas.style.height = `${height}px`;
}

function drawRoundedBar(ctx, x, y, w, h, radius) {
  const r = Math.min(radius, w / 2, h / 2);
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.lineTo(x + w - r, y);
  ctx.quadraticCurveTo(x + w, y, x + w, y + r);
  ctx.lineTo(x + w, y + h - r);
  ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
  ctx.lineTo(x + r, y + h);
  ctx.quadraticCurveTo(x, y + h, x, y + h - r);
  ctx.lineTo(x, y + r);
  ctx.quadraticCurveTo(x, y, x + r, y);
  ctx.closePath();
  ctx.fill();
}

function sampleSpeechSpectrum(analyser) {
  const targets = new Float32Array(BAR_COUNT);
  let rmsEnergy = 0;

  if (!analyser || typeof analyser.getByteFrequencyData !== 'function') {
    const fallback = Math.max(0, Math.min(1, Number(props.audioLevel) || 0));
    rmsEnergy = fallback;
    for (let i = 0; i < HALF_BARS; i += 1) {
      const dist = i / (HALF_BARS - 1);
      const envelope = 1 - dist * 0.55;
      const breath = 0.09 + 0.04 * Math.sin(phaseTime * 2.6 + i * 0.65);
      const val = Math.min(1, breath + fallback * envelope * (0.72 + 0.28 * Math.cos(phaseTime * 5 + i)));
      targets[HALF_BARS - 1 - i] = val;
      targets[HALF_BARS + i] = val;
    }
    return { targets, rmsEnergy };
  }

  const binCount = analyser.frequencyBinCount || 128;
  if (!freqData || freqData.length !== binCount) {
    freqData = new Uint8Array(binCount);
  }
  analyser.getByteFrequencyData(freqData);

  if (typeof analyser.getByteTimeDomainData === 'function') {
    const fftSize = analyser.fftSize || binCount * 2;
    if (!timeData || timeData.length !== fftSize) {
      timeData = new Uint8Array(fftSize);
    }
    analyser.getByteTimeDomainData(timeData);
    let sumSq = 0;
    for (let i = 0; i < timeData.length; i += 1) {
      const n = (timeData[i] - 128) / 128;
      sumSq += n * n;
    }
    rmsEnergy = Math.min(1, Math.sqrt(sumSq / timeData.length) * 3.6);
  }

  // Speech frequency focus: 85Hz - 3400Hz
  const sampleRate = analyser.context?.sampleRate || 48000;
  const binHz = sampleRate / ((analyser.fftSize || binCount * 2) || 256);
  const minBin = Math.max(1, Math.floor(85 / binHz));
  const maxBin = Math.min(binCount - 1, Math.max(minBin + HALF_BARS, Math.ceil(3400 / binHz)));
  const span = Math.max(1, maxBin - minBin);

  for (let i = 0; i < HALF_BARS; i += 1) {
    // Slight logarithmic distribution puts core vocal formants near center
    const ratioStart = Math.pow(i / HALF_BARS, 1.25);
    const ratioEnd = Math.pow((i + 1) / HALF_BARS, 1.25);
    const b0 = Math.min(maxBin, minBin + Math.floor(ratioStart * span));
    const b1 = Math.min(maxBin, Math.max(b0 + 1, minBin + Math.ceil(ratioEnd * span)));

    let sum = 0;
    let count = 0;
    for (let b = b0; b < b1; b += 1) {
      sum += freqData[b];
      count += 1;
    }
    const avgNorm = count > 0 ? (sum / count) / 255 : 0;

    // Gentle symmetric center-weighted vocal contour + alive breathing baseline
    const centerWeight = 1 - (i / HALF_BARS) * 0.32;
    const breath = 0.085 + 0.032 * Math.sin(phaseTime * 2.4 + i * 0.52);
    const dynamic = Math.pow(avgNorm, 0.85) * centerWeight * 0.92 + rmsEnergy * centerWeight * 0.28;
    const level = Math.max(breath, Math.min(1, breath * 0.65 + dynamic));

    targets[HALF_BARS - 1 - i] = level;
    targets[HALF_BARS + i] = level;
  }

  return { targets, rmsEnergy };
}

function renderFrame(ts) {
  if (prefersReducedMotion.value) {
    rafId = null;
    return;
  }

  const canvas = canvasRef.value;
  if (!canvas) {
    rafId = null;
    return;
  }

  const dt = lastFrameTs ? Math.min(0.05, Math.max(0.004, (ts - lastFrameTs) / 1000)) : 0.016;
  lastFrameTs = ts;
  phaseTime += dt;

  const ctx = canvas.getContext('2d');
  if (!ctx) {
    rafId = null;
    return;
  }

  const dpr = canvas.width / Math.max(1, canvasCssWidth);
  ctx.save();
  ctx.scale(dpr, dpr);
  ctx.clearRect(0, 0, canvasCssWidth, canvasCssHeight);

  const st = props.status;
  let rmsGlow = 0;

  if (st === 'recording') {
    const { targets, rmsEnergy } = sampleSpeechSpectrum(props.analyserNode);
    rmsGlow = rmsEnergy;
    for (let i = 0; i < BAR_COUNT; i += 1) {
      const target = targets[i];
      const cur = barLevels[i];
      // Fast attack, smooth decay
      const rate = target > cur ? 0.38 : 0.14;
      barLevels[i] = cur + (target - cur) * rate;
    }
  } else if (st === 'transcribing') {
    // Flowing #42A5F5 shimmer wave while RTX ASR transcribes
    rmsGlow = 0.32 + 0.12 * Math.sin(phaseTime * 3.2);
    for (let i = 0; i < BAR_COUNT; i += 1) {
      const xNorm = i / (BAR_COUNT - 1);
      const wave = 0.5 + 0.5 * Math.sin(phaseTime * 5.2 - xNorm * Math.PI * 2.4);
      const envelope = 0.45 + 0.55 * Math.sin(xNorm * Math.PI);
      const target = 0.14 + wave * envelope * 0.48;
      barLevels[i] += (target - barLevels[i]) * 0.22;
    }
  } else if (st === 'requesting_permission') {
    for (let i = 0; i < BAR_COUNT; i += 1) {
      const xNorm = i / (BAR_COUNT - 1);
      const ripple = 0.5 + 0.5 * Math.sin(phaseTime * 3.0 - Math.abs(xNorm - 0.5) * 8);
      const target = 0.11 + ripple * 0.16;
      barLevels[i] += (target - barLevels[i]) * 0.18;
    }
  } else {
    // Paused / Idle: settle smoothly to calm flat muted baseline
    for (let i = 0; i < BAR_COUNT; i += 1) {
      const target = 0.11;
      barLevels[i] += (target - barLevels[i]) * 0.18;
    }
  }

  const centerY = canvasCssHeight / 2;

  // Subtle RMS ambient glow behind center bars when speaking or transcribing
  if (rmsGlow > 0.08 && (st === 'recording' || st === 'transcribing')) {
    const glowRadius = Math.min(canvasCssWidth * 0.36, 110);
    const radial = ctx.createRadialGradient(
      canvasCssWidth / 2,
      centerY,
      2,
      canvasCssWidth / 2,
      centerY,
      glowRadius
    );
    const alpha = Math.min(0.24, rmsGlow * (props.isDark ? 0.26 : 0.18));
    radial.addColorStop(0, props.isDark ? `rgba(144, 202, 249, ${alpha.toFixed(3)})` : `rgba(66, 165, 245, ${alpha.toFixed(3)})`);
    radial.addColorStop(1, 'rgba(66, 165, 245, 0)');
    ctx.fillStyle = radial;
    ctx.fillRect(0, 0, canvasCssWidth, canvasCssHeight);
  }

  // Bar geometry
  const horizontalPad = 8;
  const usableW = Math.max(80, canvasCssWidth - horizontalPad * 2);
  const step = usableW / BAR_COUNT;
  const barW = Math.max(2.6, Math.min(4.8, step * 0.52));
  const maxBarH = canvasCssHeight - 8;
  const minBarH = 4;

  // Theme-adaptive gradient: #42A5F5 -> #1565C0 (light), #90CAF9 -> #42A5F5 (dark)
  let fillStyle;
  if (st === 'paused') {
    fillStyle = props.isDark ? 'rgba(245, 158, 11, 0.56)' : 'rgba(217, 119, 6, 0.48)';
  } else if (st === 'transcribing') {
    const shimmerPos = ((phaseTime * 0.55) % 1.4) - 0.2;
    const grad = ctx.createLinearGradient(0, 0, canvasCssWidth, 0);
    const cBase = props.isDark ? '#42A5F5' : '#1565C0';
    const cPeak = props.isDark ? '#E3F2FD' : '#64B5F6';
    grad.addColorStop(0, cBase);
    grad.addColorStop(Math.max(0.01, Math.min(0.99, shimmerPos)), cPeak);
    grad.addColorStop(1, cBase);
    fillStyle = grad;
  } else {
    const grad = ctx.createLinearGradient(0, 4, 0, canvasCssHeight - 4);
    if (props.isDark) {
      grad.addColorStop(0, '#90CAF9');
      grad.addColorStop(0.5, '#42A5F5');
      grad.addColorStop(1, '#90CAF9');
    } else {
      grad.addColorStop(0, '#42A5F5');
      grad.addColorStop(0.5, '#1565C0');
      grad.addColorStop(1, '#42A5F5');
    }
    fillStyle = grad;
  }

  ctx.fillStyle = fillStyle;

  for (let i = 0; i < BAR_COUNT; i += 1) {
    const level = barLevels[i];
    const h = Math.max(minBarH, Math.min(maxBarH, minBarH + level * (maxBarH - minBarH)));
    const x = horizontalPad + i * step + (step - barW) / 2;
    const y = centerY - h / 2;
    drawRoundedBar(ctx, x, y, barW, h, barW / 2);
  }

  ctx.restore();
  rafId = requestAnimationFrame(renderFrame);
}

function stopAnimationLoop() {
  if (rafId !== null) {
    cancelAnimationFrame(rafId);
    rafId = null;
  }
  lastFrameTs = 0;
}

function startAnimationLoop() {
  stopAnimationLoop();
  if (prefersReducedMotion.value) return;
  syncCanvasDimensions();
  rafId = requestAnimationFrame(renderFrame);
}

function stopReducedMotionSampler() {
  if (reducedMotionTimer !== null) {
    clearInterval(reducedMotionTimer);
    reducedMotionTimer = null;
  }
}

function startReducedMotionSampler() {
  stopReducedMotionSampler();
  if (!prefersReducedMotion.value) return;
  reducedMotionTimer = setInterval(() => {
    if (props.status !== 'recording') {
      throttledRms.value = props.status === 'paused' ? 0.14 : 0.08;
      return;
    }
    if (props.analyserNode && typeof props.analyserNode.getByteTimeDomainData === 'function') {
      const fftSize = props.analyserNode.fftSize || 256;
      if (!timeData || timeData.length !== fftSize) {
        timeData = new Uint8Array(fftSize);
      }
      props.analyserNode.getByteTimeDomainData(timeData);
      let sumSq = 0;
      for (let i = 0; i < timeData.length; i += 1) {
        const n = (timeData[i] - 128) / 128;
        sumSq += n * n;
      }
      throttledRms.value = Math.min(1, Math.sqrt(sumSq / timeData.length) * 3.4);
    } else {
      throttledRms.value = Math.max(0.08, Math.min(1, Number(props.audioLevel) || 0));
    }
  }, 150);
}

function onReducedMotionChange(event) {
  prefersReducedMotion.value = Boolean(event?.matches);
  if (prefersReducedMotion.value) {
    stopAnimationLoop();
    startReducedMotionSampler();
  } else {
    stopReducedMotionSampler();
    startAnimationLoop();
  }
}

watch(
  () => [props.compact, props.isDark],
  () => {
    if (!prefersReducedMotion.value) {
      syncCanvasDimensions();
    }
  }
);

watch(
  () => props.status,
  () => {
    if (!prefersReducedMotion.value && rafId === null) {
      startAnimationLoop();
    }
  }
);

onMounted(() => {
  if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
    reducedMotionMql = window.matchMedia('(prefers-reduced-motion: reduce)');
    prefersReducedMotion.value = Boolean(reducedMotionMql.matches);
    if (typeof reducedMotionMql.addEventListener === 'function') {
      reducedMotionMql.addEventListener('change', onReducedMotionChange);
    } else if (typeof reducedMotionMql.addListener === 'function') {
      reducedMotionMql.addListener(onReducedMotionChange);
    }
  }

  if (typeof ResizeObserver !== 'undefined' && hostRef.value) {
    resizeObserver = new ResizeObserver(() => {
      if (!prefersReducedMotion.value) {
        syncCanvasDimensions();
      }
    });
    resizeObserver.observe(hostRef.value);
  }

  if (prefersReducedMotion.value) {
    startReducedMotionSampler();
  } else {
    startAnimationLoop();
  }
});

onBeforeUnmount(() => {
  stopAnimationLoop();
  stopReducedMotionSampler();
  if (resizeObserver) {
    resizeObserver.disconnect();
    resizeObserver = null;
  }
  if (reducedMotionMql) {
    if (typeof reducedMotionMql.removeEventListener === 'function') {
      reducedMotionMql.removeEventListener('change', onReducedMotionChange);
    } else if (typeof reducedMotionMql.removeListener === 'function') {
      reducedMotionMql.removeListener(onReducedMotionChange);
    }
    reducedMotionMql = null;
  }
});
</script>
