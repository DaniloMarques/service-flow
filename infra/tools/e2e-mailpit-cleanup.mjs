// Takes out of Mailpit the messages that the browser flows caused (`make e2e-cleanup`): the invitations sent to e2e.invite.*@example.test.
// Only those: the search is by recipient and the removal is by id, so a message of anyone else stays.
const base = process.env.MAILPIT_URL ?? "http://localhost:8026";

const search = await fetch(`${base}/api/v1/search?query=${encodeURIComponent("to:e2e.invite.")}&limit=500`);
if (!search.ok) {
  console.log(`Mailpit is not reachable (${search.status}): nothing was taken out`);
  process.exit(0);
}
const { messages = [] } = await search.json();
const ids = messages
  .filter((message) => (message.To ?? []).some((to) => /^e2e\.invite\..+@example\.test$/.test(to.Address ?? "")))
  .map((message) => message.ID);

if (ids.length > 0) {
  const response = await fetch(`${base}/api/v1/messages`, {
    method: "DELETE",
    headers: { "content-type": "application/json" },
    body: JSON.stringify({ IDs: ids }),
  });
  if (!response.ok) throw new Error(`Mailpit refused: ${response.status}`);
}
console.log(`Mailpit: ${ids.length} message(s) of the browser flows taken out`);
