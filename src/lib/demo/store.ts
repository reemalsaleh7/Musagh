import { useSyncExternalStore } from "react";
import { DEMO_VERSION, seedDemo } from "./seed";
import type { DemoState } from "./types";

const KEY = "musagh.demo.state";
let cache: DemoState | null = null;
const listeners = new Set<() => void>();

function read(): DemoState | null {
  if (typeof window === "undefined") return null;
  try {
    const raw = window.localStorage.getItem(KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as DemoState;
    if (parsed.version !== DEMO_VERSION) return null;
    return parsed;
  } catch {
    return null;
  }
}

function write(state: DemoState) {
  try {
    window.localStorage.setItem(KEY, JSON.stringify(state));
  } catch (e) {
    console.error("Could not persist demo state", e);
  }
}

function emit() {
  listeners.forEach((l) => l());
}

export function getState(): DemoState {
  if (cache) return cache;
  const stored = read();
  if (stored) {
    cache = stored;
  } else {
    cache = seedDemo();
    if (typeof window !== "undefined") write(cache);
  }
  return cache;
}

/**
 * Applies a mutation atomically: re-reads the latest persisted state (another tab may have
 * changed it), runs `fn` on a deep copy, and only persists when `fn` completes without throwing.
 */
export function mutate<T>(fn: (draft: DemoState) => T): T {
  const base = read() ?? getState();
  const draft = structuredClone(base);
  const result = fn(draft);
  draft.rev = base.rev + 1;
  write(draft);
  cache = draft;
  emit();
  return result;
}

export function resetDemo() {
  cache = seedDemo();
  write(cache);
  emit();
}

function subscribe(cb: () => void) {
  listeners.add(cb);
  const onStorage = (e: StorageEvent) => {
    if (e.key === KEY) {
      cache = read() ?? cache;
      cb();
    }
  };
  window.addEventListener("storage", onStorage);
  return () => {
    listeners.delete(cb);
    window.removeEventListener("storage", onStorage);
  };
}

export function useDemoState(): DemoState {
  return useSyncExternalStore(subscribe, getState, getState);
}
