<template>
    <!-- The site's TipTap editor (the curated cards' Tiptap.vue) without its own
         Save and Cancel: the page that holds it saves. Same extensions, same
         menu bar, same allowed HTML (sanitizeBlurb on the way out). -->
    <div class="rich-text bg-white border rounded-2xl border-[#222222] focus-within:shadow-focus-black">
        <MenuBar v-if="editor" :editor="editor" />
        <EditorContent :editor="editor" class="rich-text-content p-4 min-h-[16rem] max-h-[50rem] overflow-y-auto break-words" />
    </div>
</template>

<script setup>
import { onBeforeUnmount, watch } from 'vue';
import { useEditor, EditorContent } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import Link from '@tiptap/extension-link';
import MenuBar from '../PageComponents/Curated/Posts/Cards/Components/MenuBar.vue';
import { sanitizeBlurb } from '../composables/useSanitize';

const props = defineProps({
    modelValue: { type: String, default: '' },
    placeholder: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);

// What the editor last sent up: the parent echoing it back is not a change.
let lastEmitted = props.modelValue;

const editor = useEditor({
    content: props.modelValue,
    extensions: [
        StarterKit,
        Link.configure({ openOnClick: false, linkOnPaste: true }),
    ],
    onUpdate: ({ editor: current }) => {
        lastEmitted = current.isEmpty ? '' : sanitizeBlurb(current.getHTML());
        emit('update:modelValue', lastEmitted);
    },
});

// The browser's own reading of the markup, so "<br />" and "<br>" are one thing.
const normalize = (html) => new DOMParser().parseFromString(html || '', 'text/html').body.innerHTML;

// Only a real outside change (a reset, other words from the server) replaces
// what is in the editor; the server's cleaned copy of what was just typed does
// not, so the cursor stays where it is after Update.
watch(() => props.modelValue, (next) => {
    if (!editor.value || next === lastEmitted) {
        return;
    }
    const current = editor.value.isEmpty ? '' : editor.value.getHTML();
    if (normalize(next) !== normalize(current)) {
        editor.value.commands.setContent(next || '', false);
    }
    lastEmitted = next;
});

onBeforeUnmount(() => editor.value?.destroy());
</script>

<style>
.rich-text .ProseMirror { outline: none; min-height: 14rem; }
.rich-text-content p { margin-bottom: 1rem; font-size: 1.6rem; line-height: 2.2rem; }
.rich-text-content h3 { font-size: 2rem; font-weight: 600; margin-bottom: 0.8rem; }
.rich-text-content h4 { font-size: 1.8rem; font-weight: 600; margin-bottom: 0.8rem; }
.rich-text-content ul { list-style: disc; padding-left: 2rem; margin-bottom: 1rem; }
.rich-text-content ol { list-style: decimal; padding-left: 2rem; margin-bottom: 1rem; }
.rich-text-content a { text-decoration: underline; }
.rich-text-content blockquote { border-left: 4px solid #d4d4d4; padding-left: 1rem; font-style: italic; margin: 1rem 0; }
</style>
