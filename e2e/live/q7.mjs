import { accounts, get, post, rec } from "./lib.mjs";
const t = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
const st = await get("/drive/status", { token: t });
const im = await post("/drive/import", { file_id: "qa-file" }, { token: t });
console.log("drive/status", st.status, st.text.slice(0, 200)); console.log("drive/import", im.status, im.text.slice(0, 200));
const free = (await get("/plans")).json.data.find((p) => p.code === "free");
console.log("free highlights:", JSON.stringify(free.highlights));
if (im.status === 409 && im.json?.code === "GOOGLE_DRIVE_NOT_CONNECTED") rec("L-DRIVE-1", "Drive", "Drive import enabled; refuses cleanly when Google is not connected", "PARTIAL", `After the server change: /drive/import -> 409 GOOGLE_DRIVE_NOT_CONNECTED (feature enabled, not 503). Connect, list and import of a real Drive file need the account holder's consent (BLOCKED). Status: ${st.text.slice(0, 120)}`);
