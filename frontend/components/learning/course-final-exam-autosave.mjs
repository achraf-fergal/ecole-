export class DebouncedAutosave {
  constructor(save, onState, delay = 650) {
    this.save = save;
    this.onState = onState;
    this.delay = delay;
    this.timer = null;
    this.pending = null;
    this.latest = null;
    this.inFlight = null;
    this.flushRequested = false;
    this.paused = false;
    this.disposed = false;
  }

  schedule(snapshot) {
    if (this.paused || this.disposed) return;
    this.latest = structuredClone(snapshot);
    this.pending = this.latest;
    this.onState("unsaved");
    clearTimeout(this.timer);
    this.timer = setTimeout(() => {
      this.timer = null;
      void this.flush();
    }, this.delay);
  }

  async flush() {
    clearTimeout(this.timer);
    this.timer = null;
    if (this.paused || this.disposed) return;
    this.flushRequested = true;
    if (this.inFlight) return this.inFlight;
    if (this.pending === null) {
      this.flushRequested = false;
      return;
    }
    this.inFlight = this.drain();
    try {
      await this.inFlight;
    } finally {
      this.inFlight = null;
    }
  }

  async retry(snapshot = this.latest) {
    if (snapshot === null || this.paused || this.disposed) return;
    this.latest = structuredClone(snapshot);
    this.pending = this.latest;
    this.flushRequested = true;
    this.onState("unsaved");
    await this.flush();
  }

  async pauseForSubmit() {
    this.paused = true;
    clearTimeout(this.timer);
    this.timer = null;
    this.pending = null;
    this.flushRequested = false;
    if (this.inFlight) await this.inFlight.catch(() => undefined);
  }

  resume() {
    if (this.disposed) return;
    this.paused = false;
  }

  dispose() {
    this.disposed = true;
    clearTimeout(this.timer);
    this.timer = null;
    this.pending = null;
    this.flushRequested = false;
  }

  async drain() {
    while (this.pending !== null && this.flushRequested && !this.paused && !this.disposed) {
      this.flushRequested = false;
      const snapshot = this.pending;
      this.pending = null;
      this.onState("saving");
      try {
        await this.save(structuredClone(snapshot));
      } catch {
        if (this.pending !== null && this.flushRequested) continue;
        this.onState("error");
        return;
      }
      if (this.pending === null) this.onState("saved");
      else this.onState("unsaved");
    }
  }
}
