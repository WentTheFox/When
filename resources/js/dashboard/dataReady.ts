import type { InjectionKey, Ref } from 'vue';

/**
 * Provided by a page that decrypts its data in stages (the Connections page): false until everything it shows has
 * been decrypted. LockedOverlay keeps its content inert until then, so nothing is written from half-decrypted state
 * (a save built from names, lists or introducers that have not arrived yet would store the wrong thing).
 */
export const DATA_READY: InjectionKey<Ref<boolean>> = Symbol('dataReady');
