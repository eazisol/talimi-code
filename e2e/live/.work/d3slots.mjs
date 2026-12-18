import { get, post } from "../lib.mjs";
const r = await get("/mentors/client-test-provider/slots?days=3");
console.log(r.status, JSON.stringify(r.json).slice(0, 600));
console.log(new Date().toISOString());
