import http from "node:http";
import net from "node:net";
import { URL } from "node:url";

// Zero-dependency fake Discord + Twitch OAuth/REST + basal-serve + SMTP server for isolated E2E tests.
// HTTP listens on PORT (default 18081) and SMTP listens on SMTP_PORT (default 18025) without touching the internet.
// Supports runtime fault injection via POST /__control and received-email inspection via GET /__emails.

const PORT = Number(process.env.PORT || 18081);
const SMTP_PORT = Number(process.env.SMTP_PORT || 18025);
const sentEmails = [];

// Discord fixtures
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

// Twitch fixtures
const TWITCH_BOT_ID = "800000001";
const TWITCH_BOT_LOGIN = "chatwardenbot";
const TWITCH_BOT_NAME = "ChatWardenBot";
const TWITCH_USER_ID = "900000001";
const TWITCH_USER_LOGIN = "teststreamer";
const TWITCH_USER_NAME = "TestStreamer";
const TWITCH_MOD_CHANNEL_ID = "900000002";
const TWITCH_MOD_LOGIN = "friendstream";
const TWITCH_MOD_NAME = "FriendStream";

const TWITCH_USERS = [
    { id: TWITCH_USER_ID, login: TWITCH_USER_LOGIN, display_name: TWITCH_USER_NAME, profile_image_url: "" },
    { id: TWITCH_MOD_CHANNEL_ID, login: TWITCH_MOD_LOGIN, display_name: TWITCH_MOD_NAME, profile_image_url: "" },
    { id: TWITCH_BOT_ID, login: TWITCH_BOT_LOGIN, display_name: TWITCH_BOT_NAME, profile_image_url: "" },
];

const CHANNELS = [
    { id: CHANNEL_GENERAL_ID, type: 0, name: "general", position: 0, permission_overwrites: [] },
    { id: CHANNEL_OFFTOPIC_ID, type: 0, name: "off-topic", position: 1, permission_overwrites: [] },
];

// Controllable fault-injection state for E2E tests (reset between scenarios via POST /__control)
const state = {
    discordMode: "ok", // "ok" | "missing_perms" | "unreachable"
    twitchMode: "ok", // "ok" | "revoked" | "unreachable"
    twitchAddModStatus: 204, // 204 | 400 | 422 | 500
};

function discordRoles() {
    const botPerms = state.discordMode === "missing_perms"
        ? PERM_VIEW
        : (PERM_VIEW | PERM_MANAGE_MESSAGES | PERM_MODERATE_MEMBERS);

    return [
        { id: GUILD_ID, name: "@everyone", position: 0, color: 0, permissions: String(PERM_VIEW) },
        {
            id: BOT_ROLE_ID,
            name: "ChatWarden",
            position: 5,
            color: 0x5865f2,
            permissions: String(botPerms),
            tags: { bot_id: BOT_ID },
        },
        { id: MOD_ROLE_ID, name: "Moderator", position: 4, color: 0x3498db, permissions: String(PERM_MANAGE_MESSAGES) },
        { id: VIP_ROLE_ID, name: "VIP", position: 2, color: 0xf1c40f, permissions: "0" },
    ];
}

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
        } else if (category === "scam" && (lower.includes("free nitro") || lower.includes("scam"))) {
            score = 0.92;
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

    // Test-only fault-injection control endpoint
    if (method === "POST" && path === "/__control") {
        const raw = await readBody(req);
        const patch = JSON.parse(raw || "{}");

        if (typeof patch.discordMode === "string") {
            state.discordMode = patch.discordMode;
        }
        if (typeof patch.twitchMode === "string") {
            state.twitchMode = patch.twitchMode;
        }
        if (typeof patch.twitchAddModStatus === "number") {
            state.twitchAddModStatus = patch.twitchAddModStatus;
        }
        if (patch.clearEmails === true) {
            sentEmails.length = 0;
        }

        return sendJson(res, 200, state);
    }

    if (method === "GET" && path === "/__emails") {
        return sendJson(res, 200, { emails: sentEmails });
    }

    // --- Fake Discord OAuth2 & REST API v10 ---
    if (method === "GET" && path === "/discord/oauth2/authorize") {
        const redirectUri = url.searchParams.get("redirect_uri") || "";
        const oauthState = url.searchParams.get("state") || "";

        if (!/^http:\/\/(127\.0\.0\.1|localhost)(:\d+)?\/auth\/discord\/callback$/.test(redirectUri)) {
            return sendJson(res, 400, { error: "invalid_redirect_uri" });
        }

        const target = new URL(redirectUri);
        target.searchParams.set("code", "fake-discord-code");
        target.searchParams.set("state", oauthState);

        res.writeHead(302, { Location: target.toString() });
        res.end();
        return;
    }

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

    if (path.startsWith(`/discord/api/v10/guilds/${GUILD_ID}`) && state.discordMode === "unreachable") {
        return sendJson(res, 503, { message: "Discord upstream unavailable" });
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}`) {
        return sendJson(res, 200, { id: GUILD_ID, name: "Test Guild", owner_id: USER_ID, roles: discordRoles() });
    }

    if (method === "GET" && path === `/discord/api/v10/guilds/${GUILD_ID}/roles`) {
        return sendJson(res, 200, discordRoles());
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

    // --- Fake Twitch OAuth2 & Helix API ---
    if (method === "GET" && path === "/twitch/oauth2/authorize") {
        const redirectUri = url.searchParams.get("redirect_uri") || "";
        const oauthState = url.searchParams.get("state") || "";

        if (!/^http:\/\/(127\.0\.0\.1|localhost)(:\d+)?\/auth\/twitch\/callback$/.test(redirectUri)) {
            return sendJson(res, 400, { error: "invalid_redirect_uri" });
        }

        const target = new URL(redirectUri);
        target.searchParams.set("code", "fake-twitch-code");
        target.searchParams.set("state", oauthState);

        res.writeHead(302, { Location: target.toString() });
        res.end();
        return;
    }

    if (method === "POST" && path === "/twitch/oauth2/token") {
        await readBody(req);
        return sendJson(res, 200, {
            access_token: "fake-twitch-user-token",
            refresh_token: "fake-twitch-refresh-token",
            expires_in: 14400,
            token_type: "bearer",
        });
    }

    if (method === "GET" && path === "/twitch/oauth2/validate") {
        if (state.twitchMode === "revoked") {
            return sendJson(res, 401, { status: 401, message: "invalid access token" });
        }
        if (state.twitchMode === "unreachable") {
            return sendJson(res, 503, { status: 503, message: "Twitch upstream unavailable" });
        }

        return sendJson(res, 200, {
            client_id: "fake-twitch-client-id",
            login: TWITCH_USER_LOGIN,
            scopes: ["user:read:moderated_channels", "channel:manage:moderators"],
            user_id: TWITCH_USER_ID,
            expires_in: 14400,
        });
    }

    if (method === "POST" && path === "/twitch/oauth2/revoke") {
        await readBody(req);
        return sendJson(res, 200, {});
    }

    if (method === "GET" && path === "/twitch/helix/users") {
        const ids = url.searchParams.getAll("id");
        const data = ids.length === 0
            ? [TWITCH_USERS[0]]
            : TWITCH_USERS.filter((u) => ids.includes(u.id));

        return sendJson(res, 200, { data });
    }

    if (method === "GET" && path === "/twitch/helix/moderation/channels") {
        if (state.twitchMode === "revoked") {
            return sendJson(res, 401, { error: "Unauthorized", status: 401, message: "Invalid OAuth token" });
        }
        if (state.twitchMode === "unreachable") {
            return sendJson(res, 503, { error: "Service Unavailable", status: 503, message: "Twitch upstream unavailable" });
        }

        return sendJson(res, 200, {
            data: [
                {
                    broadcaster_id: TWITCH_MOD_CHANNEL_ID,
                    broadcaster_login: TWITCH_MOD_LOGIN,
                    broadcaster_name: TWITCH_MOD_NAME,
                },
            ],
            pagination: {},
        });
    }

    if (method === "GET" && path === "/twitch/helix/channels") {
        const broadcasterId = url.searchParams.get("broadcaster_id") || TWITCH_USER_ID;
        return sendJson(res, 200, {
            data: [{ broadcaster_id: broadcasterId, broadcaster_language: "en" }],
        });
    }

    if (method === "POST" && path === "/twitch/helix/moderation/moderators") {
        await readBody(req);

        if (state.twitchAddModStatus === 204) {
            res.writeHead(204);
            res.end();
            return;
        }
        if (state.twitchAddModStatus === 400) {
            return sendJson(res, 400, { status: 400, message: "The user specified in user_id is already a moderator." });
        }
        if (state.twitchAddModStatus === 422) {
            return sendJson(res, 422, { status: 422, message: "The user in user_id is a VIP." });
        }

        return sendJson(res, 500, { status: 500, message: "Internal Twitch error" });
    }

    // --- Fake basal-serve inference ---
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

// Minimal fake SMTP sink (same role as Mailpit, zero extra container for CI)
const smtpServer = net.createServer((socket) => {
    let buffer = "";
    let inData = false;
    let current = { mailFrom: "", rcptTo: "", raw: "" };

    socket.on("error", () => {});
    socket.write("220 fake-smtp.local ESMTP ready\r\n");

    socket.on("data", (chunk) => {
        buffer += chunk.toString("utf8");

        while (true) {
            if (inData) {
                const endIdx = buffer.indexOf("\r\n.\r\n");
                if (endIdx === -1) break;
                current.raw = buffer.slice(0, endIdx).replace(/^\.\./gm, ".");
                buffer = buffer.slice(endIdx + 5);
                inData = false;
                sentEmails.push({ ...current });
                current = { mailFrom: "", rcptTo: "", raw: "" };
                socket.write("250 2.0.0 OK queued\r\n");
                continue;
            }

            const lineEnd = buffer.indexOf("\r\n");
            if (lineEnd === -1) break;
            const line = buffer.slice(0, lineEnd);
            buffer = buffer.slice(lineEnd + 2);
            const upper = line.toUpperCase();

            if (upper.startsWith("EHLO") || upper.startsWith("HELO")) {
                socket.write("250-fake-smtp.local\r\n250 8BITMIME\r\n");
            } else if (upper.startsWith("MAIL FROM:")) {
                current.mailFrom = line.slice(10).trim().replace(/^<|>$/g, "");
                socket.write("250 2.1.0 OK\r\n");
            } else if (upper.startsWith("RCPT TO:")) {
                current.rcptTo = line.slice(8).trim().replace(/^<|>$/g, "");
                socket.write("250 2.1.5 OK\r\n");
            } else if (upper === "DATA") {
                inData = true;
                socket.write("354 Start mail input\r\n");
            } else if (upper === "QUIT") {
                socket.write("221 2.0.0 Bye\r\n");
                socket.end();
                break;
            } else {
                socket.write("250 OK\r\n");
            }
        }
    });
});

smtpServer.listen(SMTP_PORT, "0.0.0.0", () => {
    console.log(`Fake E2E SMTP server listening on tcp://0.0.0.0:${SMTP_PORT}`);
});
