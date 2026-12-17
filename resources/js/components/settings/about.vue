<script setup>
import { ref, onMounted, onBeforeUnmount, computed, h } from 'vue'
import {
  ArrowUpRight,
  BookOpen,
  Database,
  Github,
  Globe,
  HardDrive,
  Heart,
  Linkedin,
  Loader2,
  MessageCircle,
  Server,
  Share2,
  Activity,
  CloudUpload,
  Settings,
  PackageSearch,
  Twitter,
  // Mastodon was added in Lucide ~0.335 and should be present at 0.474.
  // The socialIcon() fallback below handles the case where it is undefined.
  Mastodon,
} from 'lucide-vue-next'

// Bluesky's butterfly logo is a filled path, not in Lucide's stroke set.
// Defined as a minimal inline component to guarantee rendering.
const BlueskyIcon = {
  render: () => h('svg', {
    xmlns: 'http://www.w3.org/2000/svg',
    width: 24,
    height: 24,
    viewBox: '0 0 24 24',
    fill: 'currentColor',
    'aria-hidden': 'true',
  }, [h('path', { d: 'M12 10.8c-1.087-2.114-4.046-6.053-6.798-7.995C2.566.944 1.561 1.266.902 1.565.139 1.908 0 3.08 0 3.768c0 .69.378 5.65.624 6.479.815 2.736 3.713 3.66 6.383 3.364.136-.02.275-.039.415-.056-.138.022-.276.04-.415.056-3.912.58-7.387 2.005-2.83 7.078 5.013 5.19 6.87-1.113 7.823-4.308.953 3.195 2.05 9.271 7.733 4.308 4.267-4.308 1.172-6.498-2.74-7.078a8.741 8.741 0 0 1-.415-.056c.14.017.279.036.415.056 2.67.297 5.568-.628 6.383-3.364.246-.828.624-5.79.624-6.478 0-.69-.139-1.861-.902-2.204-.659-.298-1.664-.62-4.3 1.24C16.046 4.748 13.087 8.687 12 10.8z' })])
}
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { domData } from '../../domData'
import { getSystemInfo, downloadDiagnosticsBundle } from '../../api'
import { store } from '../../store'
import DiagnosticsSheet from './DiagnosticsSheet.vue'

// iOS app assets
import IosAppLinks from './IosAppLinks.vue'
import iosAppIcon from '../../assets/ios-app/erugo-ios-icon.png'
import iosMockupUpload from '../../assets/ios-app/ios-mockup-upload.png'

const { t } = useTranslate()
const toast = useToast()

const version = ref('unknown')
const systemInfo = ref(null)
const loading = ref(true)

// Diagnostics bundle. The password is only kept until the sheet has closed.
const diagnosticsBusy = ref(false)
const diagnosticsBundle = ref(null)
const diagnosticsSheetActive = ref(false)
let diagnosticsClearTimer = null

const downloadDiagnostics = async () => {
  if (diagnosticsBusy.value) return
  diagnosticsBusy.value = true
  try {
    clearTimeout(diagnosticsClearTimer)
    diagnosticsBundle.value = await downloadDiagnosticsBundle()
    diagnosticsSheetActive.value = true
  } catch (error) {
    toast.error(
      error.status === 429 ? t.value('settings.about.diagnostics.too_many') : t.value('settings.about.diagnostics.failed')
    )
  } finally {
    diagnosticsBusy.value = false
  }
}

const closeDiagnosticsSheet = () => {
  diagnosticsSheetActive.value = false
  // Wait for the sheet to slide away before emptying it
  diagnosticsClearTimer = setTimeout(() => (diagnosticsBundle.value = null), 400)
}

onBeforeUnmount(() => clearTimeout(diagnosticsClearTimer))

onMounted(async () => {
  const data = domData()
  version.value = data.version || 'unknown'

  // Only fetch system info for admins
  if (store.isAdmin()) {
    try {
      systemInfo.value = await getSystemInfo()
    } catch (error) {
      console.error('Failed to load system info:', error)
    } finally {
      loading.value = false
    }
  } else {
    loading.value = false
  }
})

const erugoWebsiteUrl = computed(() => {
  const baseUrl = 'https://erugo.app'
  if (version.value && version.value !== 'unknown') {
    return `${baseUrl}?version=${encodeURIComponent(version.value)}`
  }
  return baseUrl
})

const resources = computed(() => [
  { key: 'website', url: erugoWebsiteUrl.value, icon: Globe, title: 'settings.about.visit_website', desc: 'settings.about.website_desc' },
  { key: 'docs', url: 'https://erugo.app/docs/', icon: BookOpen, title: 'settings.about.documentation', desc: 'settings.about.documentation_desc' },
  { key: 'github', url: 'https://github.com/DeanWard/erugo', icon: Github, title: 'settings.about.visit_github', desc: 'settings.about.github_desc' },
  { key: 'discord', url: 'https://discord.gg/M74X2wmqY8', icon: MessageCircle, title: 'settings.about.discord', desc: 'settings.about.discord_desc' }
])

const iosFeatures = [
  { icon: Share2, n: 1 },
  { icon: Activity, n: 2 },
  { icon: CloudUpload, n: 3 },
  { icon: Settings, n: 4 }
]

const credits = [
  { name: 'Laravel', url: 'https://laravel.com', desc: 'settings.about.credits.laravel' },
  { name: 'Vue.js', url: 'https://vuejs.org', desc: 'settings.about.credits.vue' },
  { name: 'tus', url: 'https://tus.io', desc: 'settings.about.credits.tus' }
]

// ── Maintainers ──────────────────────────────────────────────────────────────
// Three layout variants are shown for team review. Pick one, remove the other
// two and the .mockup-label elements before merging upstream.
// Update names and links with real values before proposing.
const SOCIAL_ICONS = {
  github:   Github,
  linkedin: Linkedin,
  twitter:  Twitter,
  bluesky:  BlueskyIcon,
  mastodon: Mastodon,
  kofi:     Heart,
  website:  Globe,
}
const SOCIAL_LABELS = {
  github:   'GitHub',
  linkedin: 'LinkedIn',
  twitter:  'Twitter',
  bluesky:  'Bluesky',
  mastodon: 'Mastodon',
  kofi:     'Ko-fi',
  website:  'Website',
}
// Falls back to ArrowUpRight if the Lucide icon is undefined on this install
const socialIcon = (platform) => SOCIAL_ICONS[platform] ?? ArrowUpRight

const team = [
  {
    name: 'Dean Ward',
    links: {
      github: 'https://github.com/deanward',
      kofi:   'https://ko-fi.com/deanward',
    },
  },
  {
    name: 'RP',
    links: {
      linkedin: 'https://linkedin.com/in/ronaldp1',
      bluesky:  'https://bsky.app/profile/ronsv.net',
    },
  },
  {
    name: 'BlackSheep',
    links: {
      github: 'https://github.com/moutonnoireu',
    },
  },
]
// ─────────────────────────────────────────────────────────────────────────────

const databaseDisplayName = computed(() => {
  if (!systemInfo.value) return ''
  const driver = systemInfo.value.database_driver
  const names = {
    sqlite: 'SQLite',
    mysql: 'MySQL',
    pgsql: 'PostgreSQL',
    sqlsrv: 'SQL Server'
  }
  return names[driver] || driver
})

const storagePercent = computed(() => {
  const value = Number(systemInfo.value?.storage?.disk_usage_percent)
  if (!Number.isFinite(value)) return 0
  return Math.min(Math.max(value, 0), 100)
})

const emit = defineEmits(['navItemClicked'])
const handleNavItemClicked = (item) => {
  emit('navItemClicked', item)
}

const OpenExternalLink = (url) => {
  window.open(url, '_blank', 'noopener')
}
</script>

<template>
  <div class="about-page" id="about_erugo">
    <div class="about-layout">
      <div class="about-main">
        <!-- Intro -->
        <section class="sp-card about-intro">
          <div class="sp-card-body">
            <div class="about-intro-top">
              <h2>Erugo</h2>
              <span class="sp-pill accent">{{ $t('settings.about.open_source') }}</span>
            </div>
            <p class="about-lead">{{ $t('settings.about.intro') }}</p>

            <dl class="about-facts">
              <div>
                <dt>{{ $t('settings.about.version') }}</dt>
                <dd class="mono">{{ version === 'unknown' ? $t('common.unknown') : version }}</dd>
              </div>
              <div>
                <dt>{{ $t('settings.about.license') }}</dt>
                <dd>
                  <a href="https://github.com/DeanWard/erugo/blob/main/LICENSE" target="_blank" rel="noopener noreferrer">MIT</a>
                </dd>
              </div>
              <div>
                <dt>{{ $t('settings.about.created_by') }}</dt>
                <dd>
                  <a href="https://github.com/deanward" target="_blank" rel="noopener noreferrer">Dean Ward</a>
                </dd>
              </div>
            </dl>
          </div>
        </section>

        <!-- ══════════════════════════════════════════════════════════════════
             MAINTAINERS — three layout options for team review.
             Choose one, remove the other two + all .mockup-label elements,
             and update names/links before merging upstream.
             ══════════════════════════════════════════════════════════════════ -->

        <!-- ── Option A: row list ─────────────────────────────────────────── -->
        <section class="sp-card about-team about-team--rows">
          <div class="sp-card-body">
            <p class="mockup-label">Option A — List rows</p>
            <h2 class="about-team-heading">Maintainers</h2>
            <ul class="team-rows">
              <li v-for="member in team" :key="'a-' + member.name" class="team-row">
                <span class="team-name">{{ member.name }}</span>
                <span class="team-links">
                  <a
                    v-for="(url, platform) in member.links"
                    :key="platform"
                    :href="url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="`${member.name} on ${SOCIAL_LABELS[platform] || platform}`"
                    :title="SOCIAL_LABELS[platform] || platform"
                    class="social-icon-link"
                  >
                    <component :is="socialIcon(platform)" />
                  </a>
                </span>
              </li>
            </ul>
          </div>
        </section>

        <!-- ── Option B: card grid ────────────────────────────────────────── -->
        <section class="about-team about-team--cards">
          <p class="mockup-label">Option B — Card grid</p>
          <h2 class="about-team-heading sp-section-title">Maintainers</h2>
          <div class="team-cards">
            <div
              v-for="member in team"
              :key="'b-' + member.name"
              class="team-card sp-card"
            >
              <div class="sp-card-body team-card-body">
                <div class="team-card-avatar" aria-hidden="true">{{ member.name.charAt(0) }}</div>
                <span class="team-name">{{ member.name }}</span>
                <span class="team-links">
                  <a
                    v-for="(url, platform) in member.links"
                    :key="platform"
                    :href="url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="`${member.name} on ${SOCIAL_LABELS[platform] || platform}`"
                    :title="SOCIAL_LABELS[platform] || platform"
                    class="social-icon-link"
                  >
                    <component :is="socialIcon(platform)" />
                  </a>
                </span>
              </div>
            </div>
          </div>
        </section>

        <!-- ── Option C: compact inline ──────────────────────────────────── -->
        <section class="about-team about-team--compact sp-card">
          <div class="sp-card-body">
            <p class="mockup-label">Option C — Compact inline</p>
            <h2 class="about-team-heading">Maintainers</h2>
            <div class="team-compact">
              <span
                v-for="(member, idx) in team"
                :key="'c-' + member.name"
                class="team-chip"
              >
                <span class="team-name">{{ member.name }}</span>
                <a
                  v-for="(url, platform) in member.links"
                  :key="platform"
                  :href="url"
                  target="_blank"
                  rel="noopener noreferrer"
                  :aria-label="`${member.name} on ${SOCIAL_LABELS[platform] || platform}`"
                  :title="SOCIAL_LABELS[platform] || platform"
                  class="social-icon-link"
                >
                  <component :is="socialIcon(platform)" />
                </a>
                <span v-if="idx < team.length - 1" class="team-chip-sep" aria-hidden="true"></span>
              </span>
            </div>
          </div>
        </section>

        <!-- Links to the project -->
        <section class="about-resources">
          <h2 class="sp-section-title">{{ $t('settings.about.resources') }}</h2>
          <div class="resource-grid">
            <a
              v-for="item in resources"
              :key="item.key"
              :href="item.url"
              target="_blank"
              rel="noopener noreferrer"
              class="resource-link"
            >
              <span class="about-icon"><component :is="item.icon" /></span>
              <span class="resource-text">
                <strong>{{ $t(item.title) }}</strong>
                <small>{{ $t(item.desc) }}</small>
              </span>
              <ArrowUpRight class="resource-arrow" aria-hidden="true" />
            </a>
          </div>
        </section>

        <!-- iOS companion app -->
        <section class="sp-card about-companion">
          <div class="companion-top">
            <div class="companion-text">
              <div class="companion-eyebrow">
                <img :src="iosAppIcon" alt="Erugo iOS App" class="companion-icon" />
                <span class="sp-pill accent">{{ $t('settings.about.ios_app.title') }}</span>
              </div>
              <h2>{{ $t('settings.about.ios_app.app_name') }}</h2>
              <p>{{ $t('settings.about.ios_app.tagline') }}</p>
              <IosAppLinks class="companion-actions" />
            </div>
            <div class="companion-shot">
              <img :src="iosMockupUpload" alt="Erugo iOS Upload Screen" />
            </div>
          </div>

          <ul class="companion-features">
            <li v-for="feature in iosFeatures" :key="feature.n">
              <span class="about-icon"><component :is="feature.icon" /></span>
              <span>
                <strong>{{ $t(`settings.about.ios_app.feature_${feature.n}_title`) }}</strong>
                <small>{{ $t(`settings.about.ios_app.feature_${feature.n}_desc`) }}</small>
              </span>
            </li>
          </ul>
        </section>
      </div>

      <aside class="about-side">
        <!-- Server details, admins only -->
        <section class="sp-card about-system" v-if="store.isAdmin()">
          <div class="sp-card-body">
            <div class="card-heading">
              <span class="about-icon"><Server /></span>
              <h2>{{ $t('settings.about.system_info') }}</h2>
            </div>

            <div v-if="loading" class="loading-state">
              <Loader2 class="spinner" />
              {{ $t('settings.about.loading') }}
            </div>

            <template v-else-if="systemInfo">
              <dl class="system-list">
                <div>
                  <dt><Server aria-hidden="true" />PHP</dt>
                  <dd>{{ systemInfo.php_version }}</dd>
                </div>
                <div>
                  <dt><Server aria-hidden="true" />Laravel</dt>
                  <dd>{{ systemInfo.laravel_version }}</dd>
                </div>
                <div>
                  <dt><Database aria-hidden="true" />{{ $t('settings.about.database') }}</dt>
                  <dd>{{ databaseDisplayName }} {{ systemInfo.database_version }}</dd>
                </div>
                <div>
                  <dt><HardDrive aria-hidden="true" />{{ $t('settings.about.max_upload') }}</dt>
                  <dd>{{ systemInfo.max_upload_size?.formatted }}</dd>
                </div>
              </dl>

              <div class="storage" v-if="systemInfo.storage">
                <div class="storage-heading">
                  <strong>{{ $t('settings.about.storage') }}</strong>
                  <span>
                    {{ systemInfo.storage.disk_used_formatted }} {{ $t('settings.about.of') }}
                    {{ systemInfo.storage.disk_total_formatted }}
                  </span>
                </div>
                <div
                  class="storage-track"
                  role="meter"
                  :aria-label="$t('settings.about.storage')"
                  aria-valuemin="0"
                  aria-valuemax="100"
                  :aria-valuenow="storagePercent"
                >
                  <span :style="{ width: storagePercent + '%' }"></span>
                </div>
              </div>
            </template>

            <div class="diagnostics">
              <p>{{ $t('settings.about.diagnostics.description') }}</p>
              <div class="sp-card-actions">
                <button type="button" class="secondary" :disabled="diagnosticsBusy" @click="downloadDiagnostics">
                  <Loader2 v-if="diagnosticsBusy" class="spinner" />
                  <PackageSearch v-else />
                  {{
                    diagnosticsBusy
                      ? $t('settings.about.diagnostics.generating')
                      : $t('settings.about.diagnostics.button')
                  }}
                </button>
              </div>
            </div>
          </div>
        </section>

        <!-- Sponsorship -->
        <section class="sp-card about-support">
          <div class="sp-card-body">
            <span class="about-icon"><Heart /></span>
            <h2>{{ $t('settings.about.support_title') }}</h2>
            <p>
              {{ $t('settings.about.support_cta') }}
              <a href="https://ko-fi.com/deanward" target="_blank" rel="noopener noreferrer">{{
                $t('settings.about.support_link')
              }}</a>.
            </p>
            <div class="sp-card-actions">
              <button type="button" class="secondary" @click="OpenExternalLink('https://ko-fi.com/deanward')">
                <Heart />
                {{ $t('settings.about.donate') }}
              </button>
            </div>
          </div>
        </section>

        <!-- Credits -->
        <section class="about-credits">
          <h2>{{ $t('settings.about.built_with') }}</h2>
          <ul>
            <li v-for="credit in credits" :key="credit.name">
              <a :href="credit.url" target="_blank" rel="noopener noreferrer">{{ credit.name }}</a>
              <span>{{ $t(credit.desc) }}</span>
            </li>
          </ul>
        </section>
      </aside>
    </div>
    <DiagnosticsSheet
      v-if="store.isAdmin()"
      :active="diagnosticsSheetActive"
      :decryption-key="diagnosticsBundle?.key || ''"
      :filename="diagnosticsBundle?.filename || ''"
      @close="closeDiagnosticsSheet"
    />
  </div>
</template>

<style lang="scss" scoped>
// All colours come from theme variables (see styles/_settings.scss for the rules).
// The layout responds to the width of this component, not the window, because
// the settings sidebar takes a varying share of the screen.
.about-page {
  container-type: inline-size;
  --about-mono: ui-monospace, 'SF Mono', 'Monaco', 'Inconsolata', 'Roboto Mono', monospace;
  // Soft accent wash laid over the card background, for the app and support cards
  --about-wash: linear-gradient(
    115deg,
    color-mix(in srgb, var(--link-color) 12%, transparent),
    color-mix(in srgb, var(--link-color) 4%, transparent)
  );

  h2 {
    margin: 0;
  }

  a:not(.sp-link-button):not(.resource-link) {
    color: var(--link-color);
    text-decoration: none;

    &:hover {
      color: var(--link-color-hover);
      text-decoration: underline;
    }
  }

  // Cards are spaced by the grid gap, not by the shared sibling margin
  .about-layout > .about-main > *,
  .about-layout > .about-side > * {
    margin: 0;
  }

  // ---------------------------------------------------------------------------
  // Layout
  // ---------------------------------------------------------------------------
  .about-layout {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) minmax(280px, 1fr);
    gap: 24px;
    align-items: start;
  }

  .about-main,
  .about-side {
    display: flex;
    flex-direction: column;
    gap: 24px;
    min-width: 0;
  }

  // Square icon tile used on links, features and card headings
  .about-icon {
    display: inline-grid;
    place-items: center;
    width: 36px;
    height: 36px;
    flex-shrink: 0;
    border-radius: 9px;
    background: var(--sp-accent-soft);
    color: var(--sp-accent);

    svg {
      width: 18px;
      height: 18px;
    }
  }

  // ---------------------------------------------------------------------------
  // Intro
  // ---------------------------------------------------------------------------
  .about-intro .sp-card-body {
    padding: 30px;
  }

  .about-intro-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 16px;

    h2 {
      font-size: 30px;
      font-weight: 650;
      letter-spacing: -0.8px;
      line-height: 1.15;
      color: var(--sp-card-text);
    }
  }

  .about-lead {
    max-width: 62ch;
    margin: 0;
    font-size: 15px;
    line-height: 1.75;
    color: var(--sp-card-muted);
  }

  .about-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 18px 24px;
    margin: 26px 0 0;
    padding-top: 22px;
    border-top: 1px solid var(--sp-card-line);

    dt {
      font-size: 12px;
      font-weight: 400;
      margin-bottom: 6px;
      color: var(--sp-card-muted);
    }

    dd {
      margin: 0;
      font-size: 14px;
      font-weight: 600;
      color: var(--sp-card-text);
      overflow-wrap: anywhere;
    }

    .mono {
      font-family: var(--about-mono);
      font-weight: 500;
    }
  }

  // ---------------------------------------------------------------------------
  // Resources
  // ---------------------------------------------------------------------------
  .about-resources .sp-section-title {
    margin-bottom: 14px;
  }

  .resource-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
  }

  .resource-link {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px;
    border: 1px solid var(--sp-card-line);
    border-radius: var(--sp-radius);
    background: var(--panel-section-background-color);
    color: var(--sp-card-text);
    text-decoration: none;
    transition: border-color 0.15s ease, background 0.15s ease;

    &:hover {
      border-color: var(--sp-accent-line);
      background: linear-gradient(var(--sp-card-hover), var(--sp-card-hover)), var(--panel-section-background-color);
      color: var(--sp-card-text);

      .resource-arrow {
        color: var(--sp-accent);
      }
    }
  }

  .resource-text {
    flex: 1;
    min-width: 0;

    strong {
      display: block;
      font-size: 14px;
      font-weight: 600;
    }

    small {
      display: block;
      margin-top: 3px;
      font-size: 12px;
      line-height: 1.4;
      color: var(--sp-card-muted);
    }
  }

  .resource-arrow {
    width: 16px;
    height: 16px;
    align-self: flex-start;
    color: var(--sp-card-muted);
    transition: color 0.15s ease;
  }

  // ---------------------------------------------------------------------------
  // iOS companion app
  // ---------------------------------------------------------------------------
  .about-companion {
    overflow: hidden;
    background: var(--about-wash), var(--panel-section-background-color);
    border-color: var(--sp-accent-line);
  }

  .companion-top {
    display: flex;
    align-items: flex-end;
    gap: 12px;
    padding: 28px 0 0 28px;
  }

  .companion-text {
    flex: 1;
    min-width: 0;
    padding-bottom: 28px;

    h2 {
      font-size: 23px;
      font-weight: 650;
      line-height: 1.25;
      letter-spacing: -0.5px;
      color: var(--sp-card-text);
    }

    p {
      margin: 10px 0 0;
      font-size: 14px;
      line-height: 1.6;
      color: var(--sp-card-muted);
    }
  }

  .companion-eyebrow {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
  }

  .companion-icon {
    width: 48px;
    height: 48px;
    border-radius: 11px;
    border: 1px solid var(--sp-card-line);
  }

  .companion-actions {
    margin-top: 20px;
  }

  .companion-shot {
    flex: 0 1 280px;
    min-width: 0;
    align-self: flex-end;
    margin: 0 0 -18px;

    img {
      display: block;
      width: 100%;
      height: auto;
    }
  }

  .companion-features {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px 24px;
    margin: 0;
    padding: 22px 28px 26px;
    list-style: none;
    border-top: 1px solid var(--sp-card-line);

    li {
      display: flex;
      align-items: flex-start;
      gap: 12px;
    }

    strong {
      display: block;
      font-size: 14px;
      font-weight: 600;
      color: var(--sp-card-text);
    }

    small {
      display: block;
      margin-top: 3px;
      font-size: 12px;
      line-height: 1.45;
      color: var(--sp-card-muted);
    }
  }

  // ---------------------------------------------------------------------------
  // System information
  // ---------------------------------------------------------------------------
  .card-heading {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 14px;

    h2 {
      font-size: 16px;
      font-weight: 600;
      color: var(--sp-card-text);
    }
  }

  .loading-state {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 0;
    font-size: 14px;
    color: var(--sp-card-muted);

    .spinner {
      width: 18px;
      height: 18px;
      animation: about-spin 1s linear infinite;
    }
  }

  .system-list {
    margin: 0 0 22px;

    > div {
      display: flex;
      justify-content: space-between;
      align-items: baseline;
      gap: 16px;
      padding: 13px 0;
      border-bottom: 1px solid var(--sp-card-line);
    }

    dt {
      display: flex;
      align-items: center;
      gap: 6px;
      font-size: 13px;
      font-weight: 400;
      white-space: nowrap;
      color: var(--sp-card-muted);

      svg {
        width: 14px;
        height: 14px;
      }
    }

    dd {
      min-width: 0;
      margin: 0;
      font-family: var(--about-mono);
      font-size: 12px;
      text-align: right;
      overflow-wrap: anywhere;
      color: var(--sp-card-text);
    }
  }

  .storage-heading {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 4px 12px;
    font-size: 13px;

    strong {
      font-weight: 600;
      color: var(--sp-card-text);
    }

    span {
      font-family: var(--about-mono);
      font-size: 12px;
      color: var(--sp-card-muted);
    }
  }

  .diagnostics {
    margin-top: 22px;
    padding-top: 18px;
    border-top: 1px solid var(--sp-card-line);

    p {
      margin: 0 0 14px;
      font-size: 13px;
      line-height: 1.5;
      color: var(--sp-card-muted);
    }

    .sp-card-actions {
      display: flex;
      justify-content: flex-end;
    }

    .spinner {
      animation: about-spin 1s linear infinite;
    }
  }

  .storage-track {
    height: 6px;
    margin-top: 10px;
    border-radius: 6px;
    overflow: hidden;
    background: var(--sp-card-line);

    span {
      display: block;
      height: 100%;
      border-radius: 6px;
      background: var(--link-color);
      transition: width 0.3s ease;
    }
  }

  // ---------------------------------------------------------------------------
  // Support
  // ---------------------------------------------------------------------------
  .about-support {
    background: var(--about-wash), var(--panel-section-background-color);
    border-color: var(--sp-accent-line);

    h2 {
      margin-top: 16px;
      font-size: 16px;
      font-weight: 600;
      color: var(--sp-card-text);
    }

    p {
      margin: 8px 0 18px;
      font-size: 14px;
      line-height: 1.6;
      color: var(--sp-card-muted);
    }
  }

  // ---------------------------------------------------------------------------
  // Credits (sits on the page background, not a card)
  // ---------------------------------------------------------------------------
  .about-credits {
    padding: 4px 4px 0;

    h2 {
      margin-bottom: 8px;
      font-size: 11px;
      font-weight: 700;
      letter-spacing: 1.1px;
      text-transform: uppercase;
      color: var(--sp-muted);
    }

    ul {
      margin: 0;
      padding: 0;
      list-style: none;
    }

    li {
      display: flex;
      justify-content: space-between;
      align-items: baseline;
      flex-wrap: wrap;
      gap: 4px 12px;
      padding: 10px 0;
      font-size: 13px;
      border-bottom: 1px solid var(--sp-line);

      &:last-child {
        border-bottom: 0;
      }

      a {
        font-weight: 600;
      }

      span {
        color: var(--sp-muted);
      }
    }
  }

  // ---------------------------------------------------------------------------
  // Maintainers — MOCKUP: three layout options (remove label + unused options)
  // ---------------------------------------------------------------------------

  // Small banner visible only during the mockup review phase
  .mockup-label {
    margin: 0 0 10px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1px;
    text-transform: uppercase;
    color: var(--sp-accent);
    opacity: 0.7;
  }

  .about-team-heading {
    font-size: 16px;
    font-weight: 600;
    color: var(--sp-card-text);
    margin-bottom: 14px;

    // When used as sp-section-title (Option B sits outside a card)
    &.sp-section-title {
      margin-bottom: 12px;
    }
  }

  // Shared: small clickable icon button used across all three options
  .social-icon-link {
    display: inline-grid;
    place-items: center;
    width: 30px;
    height: 30px;
    border-radius: 7px;
    color: var(--sp-card-muted);
    text-decoration: none;
    transition: color 0.15s ease, background 0.15s ease;

    svg {
      width: 16px;
      height: 16px;
    }

    &:hover {
      color: var(--sp-accent);
      background: var(--sp-accent-soft);
      text-decoration: none;
    }
  }

  // Shared: name text within any option
  .team-name {
    font-size: 14px;
    font-weight: 600;
    color: var(--sp-card-text);
  }

  // Shared: row of icon links
  .team-links {
    display: flex;
    align-items: center;
    gap: 2px;
    flex-shrink: 0;
  }

  // ── Option A: row list ───────────────────────────────────────────────────
  .about-team--rows {
    .team-rows {
      margin: 0;
      padding: 0;
      list-style: none;
    }

    .team-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      padding: 11px 0;
      border-bottom: 1px solid var(--sp-card-line);

      &:last-child {
        border-bottom: 0;
        padding-bottom: 0;
      }

      &:first-child {
        padding-top: 0;
      }
    }
  }

  // ── Option B: card grid ──────────────────────────────────────────────────
  .about-team--cards {
    .team-cards {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
      gap: 12px;
    }

    .team-card-body {
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      gap: 10px;
      padding: 20px 16px;
    }

    .team-card-avatar {
      display: grid;
      place-items: center;
      width: 46px;
      height: 46px;
      border-radius: 50%;
      font-size: 20px;
      font-weight: 650;
      color: var(--sp-accent);
      background: var(--sp-accent-soft);
      flex-shrink: 0;
    }
  }

  // ── Option C: compact inline ─────────────────────────────────────────────
  .about-team--compact {
    .team-compact {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
    }

    .team-chip {
      display: flex;
      align-items: center;
      gap: 4px;
    }

    .team-chip-sep {
      display: inline-block;
      width: 1px;
      height: 18px;
      margin: 0 10px;
      background: var(--sp-card-line);
    }
  }

  // ---------------------------------------------------------------------------
  // Responsive (by component width)
  // ---------------------------------------------------------------------------
  @container (max-width: 860px) {
    .about-layout {
      grid-template-columns: minmax(0, 1fr);
    }

    .about-side {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      align-items: start;
    }

    .about-credits {
      grid-column: 1 / -1;
    }
  }

  @container (max-width: 620px) {
    .about-side {
      grid-template-columns: minmax(0, 1fr);
    }

    .resource-grid,
    .companion-features {
      grid-template-columns: minmax(0, 1fr);
    }

    .about-intro .sp-card-body {
      padding: 22px;
    }

    .about-intro-top h2 {
      font-size: 26px;
    }

    // Phone picture moves under the text
    .companion-top {
      flex-direction: column;
      align-items: stretch;
      padding: 22px 22px 0;
    }

    .companion-text {
      padding-bottom: 0;
    }

    .companion-shot {
      flex: none;
      width: min(320px, 100%);
      margin: 4px -22px -14px auto;
    }

    .companion-features {
      padding: 20px 22px 22px;
    }
  }
}

@keyframes about-spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

@media (prefers-reduced-motion: reduce) {
  .about-page .loading-state .spinner {
    animation-duration: 3s;
  }
}
</style>
