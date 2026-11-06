// Fails fast with a clear message when the servers the suite needs are not running.
const baseURL = (process.env.E2E_BASE_URL ?? "http://localhost:8380").replace(/\/+$/, "");
const apiURL = (process.env.E2E_API_URL ?? "http://127.0.0.1:8300/api/v1").replace(/\/+$/, "");

async function check(url, label, accept) {
  try {
    const response = await fetch(url, { headers: { Accept: accept } });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
  } catch (error) {
    throw new Error(
      `${label} is not reachable at ${url} (${error instanceof Error ? error.message : error}). ` +
        "Start the servers first - see e2e/README.md.",
    );
  }
}

export default async function globalSetup() {
  await check(`${apiURL}/plans`, "Laravel API (E2E_API_URL)", "application/json");
  // First request also makes Vite compile the app shell before the first test's timer starts.
  await check(`${baseURL}/login`, "Frontend (E2E_BASE_URL)", "text/html");
}
