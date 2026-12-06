<template>
  <div class="form__control--options" v-if="item.type == 'repeatable'">
    <input type="hidden" :name="name" v-model="values"/>

    <rd-repeatable-rows
      :rows="items"
      :add-label="`Add ${item.repeatableName || 'row'}`"
      @add="addRepeatable(item)"
      @remove="removeRepeatable($event.row, $event.index)"
    >
      <template #row="{ row }">
        <template v-for="(cell, cellKey) of row" :key="`hidden-${cellKey}`">
          <input
            type="hidden"
            v-model="cell.content"
            v-if="cell.hide_field && cellKey !== '_key'"
          />
        </template>
        <template v-for="(cell, cellKey) of row" :key="cell._key">
          <div class="repeatable-rows__field" v-if="cellKey !== '_key' && !cell.hide_field">
            <label class="form__label" v-if="!cell.hide_label">{{ cell.name }}</label>
            <rd-content-editor-field :item="cell"></rd-content-editor-field>
          </div>
        </template>
      </template>
    </rd-repeatable-rows>

    <button class="button button--green repeatable-rows__add" v-if="imageField" @click.prevent.stop="pickImages">
      <i class="fa fa-images"></i> Add several images
    </button>
  </div>
</template>

<script setup>
  import { ref, watch, onMounted, onUnmounted, getCurrentInstance } from 'vue';
  import swal from 'sweetalert';
  import eventBus from '../eventBus';
  import { useUiStore } from '../stores/ui';

  const props = defineProps(['item', 'name', 'value']);
  const emit = defineEmits(['input', 'update:modelValue']);

  const ui = useUiStore();
  const pickerId = getCurrentInstance().uid;

  // rows with a single image field can be filled by picking several files at once
  const imageFields = (props.item.fields || []).filter(field => field.page_content_type_id === 4);
  const imageField = imageFields.length === 1 ? imageFields[0] : null;

  const items = ref([]);
  const values = ref([]);

  function uid() {
    return Date.now().toString(36) + Math.random().toString(36).substr(2);
  }

  function addRepeatable(item, content = {}) {
    let data = {};
    item.fields.forEach(field => {
      let f = JSON.parse(JSON.stringify(field));
      f.content = content[f.field] ?? '';
      f._key = `repeatable_${f.field}_${uid()}`;
      data[f.field] = f;
    });
    data._key = `repeatable_${uid()}`;

    items.value.push(data);

  }

  function pickImages() {
    eventBus.emit('media-set-type', 'Image');
    ui.media.multiple = true;
    ui.media.showModal = true;
    ui.media.model = pickerId;
  }

  function addImages({ model, ids }) {
    if (model !== pickerId) return;
    ids.forEach(id => addRepeatable(props.item, { [imageField.field]: id }));
  }

  onMounted(() => eventBus.on('selecting-files', addImages));
  onUnmounted(() => eventBus.off('selecting-files', addImages));

  function removeRepeatable(item, index) {
    swal({
      title: 'Are you sure?',
      icon: 'warning',
      buttons: true,
      dangerMode: true,
    }).then(value => {
      if (value) {
        items.value.splice(index, 1);
      }
    });
  }

  watch(items, () => {
    emit('input', items.value);
    emit('update:modelValue', items.value);
    values.value = JSON.stringify(items.value);
  }, { deep: true });

  // created
  let value = props.value;
  // convert the value to an object, if it is a string
  if (value && typeof value === 'string') {
    value = JSON.parse(value);
  }
  if (value && value.length > 0) {
    items.value = [];
    value.forEach(item => {
      items.value.push(item);
    });
  }

  items.value = items.value.map(item => {
    for (const key in item) {
      if (key === '_key') {
        continue;
      }

      item[key]._key = `repeatable_${key}_${uid()}`
    }

    item._key = `repeatable_${uid()}`
    return item;
  })
</script>
