export async function saveBeforePublish({ dirty, hasDraft, save, publish }) {
  if (dirty) {
    const saved = await save();
    if (!saved) throw new Error("Draft save did not complete.");
  } else if (!hasDraft) {
    throw new Error("There is no saved draft to publish.");
  }
  return publish();
}
