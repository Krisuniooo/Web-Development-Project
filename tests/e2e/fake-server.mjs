import http from "node:http";
import { URL } from "node:url";

// Zero-dependency fake Discord OAuth/REST + basal-serve server for isolated E2E tests.
// Listens on PORT (default 18081) and responds deterministically without touching the internet.

const PORT = Number(process.env.PORT || 18081);

const BOT_ID = "100000000000000001";
const USER_ID = "200000000000000002";
const GUILD_ID = "300000000000000003";
const BOT_ROLE_ID = "400000000000000001";
const MOD_ROLE_ID = "400000000000000002";
const VIP_ROLE_ID = "400000000000000003";
const CHANNEL_GENERAL_ID = "500000000000000001";
const CHANNEL_OFFTOPIC_ID = "500000000000000002";

const PERM_VIEW = 1n << 10n;
const PERM_MANAGE_MESSAGES = 1n << 13n;
const PERM_MODERATE_MEMBERS = 1n << 40n;

const ROLES = [
    { id: GUILD_ID, name: "@everyone", position: 0, color: 0, permissions: String(PERM_VIEW) },
    {
        id: BOT_ROLE_ID,
        name: "ChatWarden",
        position: 5,
        color: 0x5865f2,
        permissions: String(PERM_VIEW | PERM_MANAGE_MESSAGES | PERM_MODERATE_MEMBERS),
        tags: { bot_id: BOT_ID },
    },
    { id: MOD_ROLE_ID, name: "Moderator", position: 4, color: 0x3498db, permissions: String(PERM_MANAGE_MESSAGES) },
    { id: VIP_ROLE_ID, name: "VIP", position: 2, color: 0xf1c40f, permissions: "0" },
];

const CHANNELS = [
    { id: CHANNEL_GENERAL_ID, type: 0, name: "general", position: 0, permission_overwrites: [] },
    { id: CHANNEL_OFFTOPIC_ID, type: 0, name: "off-topic", position: 1, permission_overwrites: [] },
];

function sendJson(res, status, data) {
    const body = JSON.stringify(data);
    res.writeHead(status, {
        "Content-Type": "application/json; charset=utf-8",
        "Content-Length": Buffer.byteLength(body),
    });
    res.end(body);
}

function readBody(req) {
    return new Promise((resolve, reject) => {
        const chunks = [];
        req.on("data", (chunk) => chunks.push(chunk));
        req.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
        req.on("error", reject);
    });
}

function scoreMessage(text, questions) {
    const lower = String(text || "").toLowerCase();
    const answers = {};

    for (const category of Object.keys(questions || {})) {
        let score = 0.04;

        if (category === "profanity" && (lower.includes("badword") || lower.includes("swear"))) {
            score = 0.94;
        } else if (category === "harassment" && lower.includes("insult")) {
            score = 0.91;
        } else if (category === "racism" && lower.includes("slur")) {
            score = 0.95;
        }

        answers[category] = { noul: score };
    }

    return { answers };
}

const server = http.createServer(async (req, res) => {
    const url = new URL(req.url || "/", `http://${req.headers.host || "localhost"}`);
    const path = url.pathname;
    const method = req.method || "GET";

    if (method === "GET" && (path === "/health" || path === "/basal/mini/health" || path === "/basal/pico/health")) {
        return sendJson(res, 200, { status: "ok" });
    }

    // Fake Discord OAuth2 consent: immediately redirect back to the local app callback with code + state
    if (method === "GET" && path === "/discord/oauth2/authorize") {
        const redirectUri = url.searchParams.get("redirect_uri") || "";
        const state = url.searchParams.get("state") || "";

        if (!/^http:\/\/(127\.0\.0\.1|localhost)(:\d+)?\/auth\/discord\/callback$/.test(redirectUri)) {
            return sendJson(res, 400, { error: "invalid_redirect_uri" });
        }

        const target = new URL(redirectUri);
        target.searchParams.set("code", "fake-discord-code");
        target.searchParams.set("state", state);

        res.writeHead(302, { Location: target.toString() });
        res.end();
        return;
    }

    // Fake Discord REST API v10
    if (method === "POST" && path === "/discord/api/v10/oauth2/token") {
        await readBody(req);
        return sendJson(res, 200, {
            access_token: "fake-discord-user-token",
            token_type: "Bearer",
            expires_in: 3600,
        });
    }

    if (method === "GET" && path === "/discord/api/v10/users/@me") {
        const auth = String(req.headers.authorization || "");

        if (auth.startsWith("Bot ")) {
            return sendJson(res, 200, { id: BOT_ID, username: "ChatWardenTestBot", discriminator: "0", avatar: null });
        }

        return sendJson(res, 200, {
            id: USER_ID,
            username: "testmod",
            global_name: "Test Mod",
            discriminator: "0",
            avatar: null,
        });
    }

    if (method === "GET" && path === "/discord/api/v10/users/@me/guilds") {
        return sendJson(res, 200, [
            { id: GUILD_ID, name: "Test Guild", icon: null, owner: true, permissions: "2147483647" },
        ]);
    }

    if (method === "GET" && /^\/discord\/api\/v10\/users\/\d+$/.test(path)) {
        const id = path.split("/").pop();
        return sendJson(res, 200, { id, username: "RuleBreaker", discriminator: "0", avatar: null });
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}`) {
        return sendJson(res, 200, { id: GUILD_ID, name: "Test Guild", owner_id: USER_ID, roles: ROLES });
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}/roles`) {
        return sendJson(res, 200, ROLES);
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}/channels`) {
        return sendJson(res, 200, CHANNELS);
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}/members/${BOT_ID}`) {
        return sendJson(res, 200, { user: { id: BOT_ID }, roles: [BOT_ROLE_ID] });
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}/members/${USER_ID}`) {
        return sendJson(res, 200, { user: { id: USER_ID }, roles: [] });
    }

    // Fake basal-serve inference
    if (method === "POST" && (path === "/basal/mini/v1/systemone" || path === "/basal/pico/v1/systemone")) {
        const raw = await readBody(req);
        const payload = JSON.parse(raw || "{}");
        return sendJson(res, 200, scoreMessage(payload.state, payload.questions));
    }

    return sendJson(res, 404, { message: `Fake server has no route for ${method} ${path}` });
});

server.listen(PORT, "0.0.0.0", () => {
    console.log(`Fake E2E API server listening on http://0.0.0.0:${PORT}`);
});
