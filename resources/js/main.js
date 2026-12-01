import './bootstrap';
import '../sass/main.scss';
import 'vue-multiselect/dist/vue-multiselect.min.css';
import * as Vue from 'vue';
const { createApp, reactive, watch, onMounted } = Vue;
import { createPinia } from 'pinia';
import { storeToRefs } from 'pinia';
import kebabCase from 'lodash.kebabcase';
import swal from 'sweetalert';
import dragula from 'dragula';

import eventBus from './eventBus';
import { useUiStore } from './stores/ui';
import { useConfigStore } from './stores/config';
import { registerDirectives } from './directives/_directives';

import DateTimePicker from './components/DateTimePicker.vue';
import DatePicker from './components/DatePicker.vue';
import RichText from './components/RichText.vue';
import Tags from './components/Tags.vue';
import Pages from './components/Pages.vue';
import PagesBranch from './components/PagesBranch.vue';
import PagesRepeatable from './components/PagesRepeatable.vue';
import PagesSettings from './components/PagesSettings.vue';
import ContentEditorField from './components/ContentEditorField.vue';
import Settings from './components/Settings.vue';
import Media from './components/Media.vue';
import MediaBranch from './components/MediaBranch.vue';
import MediaFile from './components/MediaFile.vue';
import Image from './components/Image.vue';
import Images from './components/Images.vue';
import File from './components/File.vue';
import Link from './components/Link.vue';
import LinkForm from './components/LinkForm.vue';
import SiteMap from './components/SiteMap.vue';
import FormOptions from './components/FormOptions.vue';
import FormRepeatable from './components/FormRepeatable.vue';
import Icon from './components/Icon.vue';
import SelectAsTags from './components/SelectAsTags.vue';
import ProductVariations from './components/ProductVariations.vue';
import FormEmail from './components/FormEmail.vue';
import ColourPicker from './components/ColourPicker.vue';
import ColourSet from './components/ColourSet.vue';
import ContentBlocks from './components/ContentBlocks.vue';
import PageBuilderPanel from './components/PageBuilderPanel.vue';
import AddBlockModal from './components/AddBlockModal.vue';
import Workspace from './components/Workspace.vue';
import WorkspaceFormField from './components/WorkspaceFormField.vue';
import PaneResizer from './components/PaneResizer.vue';
import RepeatableRows from './components/RepeatableRows.vue';

window.dragula = dragula;
window.swal = swal;

// kebabCase drops '&' entirely; 'bars & clubs' should become 'bars-and-clubs' not 'bars-clubs'
const slugify = (text) => kebabCase(String(text ?? '').replace(/&/g, ' and '));
window.slugify = slugify;

const pinia = createPinia();

// instantiate the stores up-front so the window.app shim and the root component
// share the same reactive state.
const ui = useUiStore(pinia);
const config = useConfigStore(pinia);

// backwards-compatible window.app: the admin blade's inline <script> blocks set
// config (richEditor/colourSet/siteUrl/user) on window.app AFTER this bundle
// loads, and the rich-text editor reads window.app.media/sitemap. proxy those
// onto the pinia stores so existing markup keeps working untouched.
const configKeys = new Set(['richEditor', 'colourSet', 'siteUrl', 'publicUrl', 'user']);
window.app = new Proxy(
  {},
  {
    get(_target, prop) {
      if (configKeys.has(prop)) return config[prop];
      return ui[prop];
    },
    set(_target, prop, value) {
      if (configKeys.has(prop)) {
        config[prop] = value;
      } else {
        ui[prop] = value;
      }
      return true;
    },
  }
);

const app = createApp({
  setup() {
    const uiRefs = storeToRefs(ui);

    // triggers the form to submit from the tabbed buttons
    const submitForm = (type) => {
      document.getElementById('form--submit').value = type;
      document.getElementById('model-form').submit();
    };

    // copies the page meta url to the clipboard
    const copyUrl = () => {
      const string = `${config.publicUrl}/${ui.content.uri}`;
      const el = document.createElement('textarea');
      el.value = string;
      document.body.appendChild(el);
      el.select();
      document.execCommand('copy');
      document.body.removeChild(el);
    };

    // updates the meta slug from the content name
    const updateSlug = () => {
      ui.content.uri = slugify(ui.content.name);
    };

    const clone = (data) => JSON.parse(JSON.stringify(data));

    const handleBulk = (e) => {
      const form = e.target.closest('form');
      if (form && ui.bulkAction) {
        swal({
          title: 'Are you sure?',
          icon: 'warning',
          buttons: true,
          dangerMode: true,
        }).then((value) => {
          if (value) {
            form.submit();
          } else {
            ui.bulkAction = false;
          }
        });
      }
    };

    // current value of each multi-select by field name, pipe-delimited like the hidden input
    const fieldValues = reactive({});
    eventBus.on('field-value', ({ name, value }) => {
      fieldValues[name] = value;
    });

    const tabVisible = (field, value) => String(fieldValues[field] ?? '')
      .split('|')
      .includes(String(value));

    // vue's mount swaps the container's markup for the rendered template, so read the tabs lazily
    // (after render) from the data attributes instead of in setup
    const tabConditions = () => [...document.querySelectorAll('#app .tab__nav li[data-tab]')].map((el) => ({
      slug: el.dataset.tab,
      field: el.dataset.showWhenField,
      value: el.dataset.showWhenValue,
    }));
    const isTabShown = (condition) => condition.field === undefined || tabVisible(condition.field, condition.value);

    // an active tab that is hidden (unticked, or restored from the session) falls back to the first visible one
    const ensureVisibleTab = () => {
      const conditions = tabConditions();
      const active = conditions.find((condition) => condition.slug === ui.tab);
      if (!active || isTabShown(active)) return;

      const fallback = conditions.find(isTabShown);
      if (fallback) ui.tab = fallback.slug;
    };

    // not immediate: the fields report their initial values while the app mounts
    watch([() => ui.tab, fieldValues], ensureVisibleTab, { deep: true });
    onMounted(ensureVisibleTab);

    return {
      ...uiRefs,
      tabVisible,
      submitForm,
      copyUrl,
      updateSlug,
      clone,
      handleBulk,
    };
  },
});

app.use(pinia);

// only boot echo when a pusher key has been supplied at build time
if (import.meta.env.VITE_PUSHER_APP_KEY && window.Echo) {
  window.Echo.private('refinedCMS.media.updated').listenToAll((e, data) => {
    if (data?.media) {
      eventBus.emit('media-updated', data.media);
    }
  });
}

app.component('rd-date-time-picker', DateTimePicker);
app.component('rd-date-picker', DatePicker);
app.component('rd-rich-text', RichText);
app.component('rd-tags', Tags);
app.component('rd-form-email', FormEmail);
app.component('rd-select-as-tags', SelectAsTags);
app.component('rd-pages', Pages);
app.component('rd-pages-branch', PagesBranch);
app.component('rd-pages-repeatable', PagesRepeatable);
app.component('rd-pages-settings', PagesSettings);
app.component('rd-content-editor-field', ContentEditorField);
app.component('rd-settings', Settings);
app.component('rd-media', Media);
app.component('rd-media-branch', MediaBranch);
app.component('rd-media-file', MediaFile);
app.component('rd-image', Image);
app.component('rd-images', Images);
app.component('rd-file', File);
app.component('rd-link', Link);
app.component('rd-link-form', LinkForm);
app.component('rd-sitemap', SiteMap);
app.component('rd-form-options', FormOptions);
app.component('rd-form-repeatable', FormRepeatable);
app.component('rd-product-variations', ProductVariations);
app.component('rd-colour-picker', ColourPicker);
app.component('rd-colour-set', ColourSet);
app.component('rd-content-blocks', ContentBlocks);
app.component('rd-page-builder-panel', PageBuilderPanel);
app.component('rd-add-block-modal', AddBlockModal);
app.component('rd-workspace', Workspace);
app.component('rd-workspace-form-field', WorkspaceFormField);
app.component('rd-pane-resizer', PaneResizer);
app.component('rd-repeatable-rows', RepeatableRows);
app.component('Icon', Icon);

registerDirectives(app);

// registration hook for satellite packages (e.g. form-builder) whose bundles
// load after this one: they register their components/directives into this same
// app before it mounts. mount is deferred to DOMContentLoaded so any package
// <script> in the page body has already run by then.
const registerComponent = (name, component) => app.component(name, component);
const registerComponents = (map) => {
  Object.entries(map).forEach(([name, component]) => app.component(name, component));
};

// expose the Vue runtime so satellite bundles can share it instead of bundling
// their own copy (a second Vue instance breaks component registration). The flat
// global is what satellite IIFE bundles map their external `vue` import to.
window.RefinedCMSVue = Vue;

window.RefinedCMS = {
  Vue,
  app,
  pinia,
  ui,
  config,
  eventBus,
  registerComponent,
  registerComponents,
};

let mounted = false;
const boot = () => {
  if (mounted) return;
  mounted = true;
  app.mount('#app');
};
window.RefinedCMS.boot = boot;

if (document.readyState === 'loading') {
  window.addEventListener('DOMContentLoaded', boot);
} else {
  boot();
}

window.vueApp = app;
