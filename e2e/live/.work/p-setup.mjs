import { accounts, get, post, put } from "../lib.mjs";
const tp = (await post("/auth/login", { email: accounts.p.email, password: accounts.p.password })).json; const t = tp.token ?? tp.data?.token;
const png = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==", "base64");
const fd = new FormData(); fd.append("certificate", new Blob([png], { type: "image/png" }), "qa-certificate.png");
const up = await post("/mentor/profile/certificate", undefined, { token: t, form: fd });
const me = await get("/mentor/profile", { token: t });
const d = me.json.data ?? me.json;
console.log("pid",d.profile_id); console.log("cert", up.status, "profile id", d.id, "status", d.verification_status, "plan", d.provider_plan_active, Object.keys(d).join(","));
