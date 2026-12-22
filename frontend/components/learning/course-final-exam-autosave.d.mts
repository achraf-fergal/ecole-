export type AutosaveState = "unsaved" | "saving" | "saved" | "error";

export class DebouncedAutosave<T> {
  constructor(save: (snapshot: T) => Promise<unknown>, onState: (state: AutosaveState) => void, delay?: number);
  schedule(snapshot: T): void;
  flush(): Promise<void>;
  retry(snapshot?: T | null): Promise<void>;
  pauseForSubmit(): Promise<void>;
  resume(): void;
  dispose(): void;
}
