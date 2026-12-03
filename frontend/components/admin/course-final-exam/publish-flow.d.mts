export function saveBeforePublish<T>(input: {
  dirty: boolean;
  hasDraft: boolean;
  save: () => Promise<unknown>;
  publish: () => Promise<T>;
}): Promise<T>;
