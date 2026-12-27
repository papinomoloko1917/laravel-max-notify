// Run only in an isolated test namespace. Synthetic credentials and fixtures.
import { createServer } from "node:http";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
const hash = (text) => createHash("md5").update(text).digest("hex");
const [scene, ipc, target] = ["scene", "ipc", "target"].map((name) =>
    readFileSync(name + ".jpg"),
);
let sequence = 0;
createServer((req, res) => {
    const channel = Number(
        new URL(req.url, "http://localhost").searchParams.get("channel"),
    );
    const fields = Object.fromEntries(
        [
            ...String(req.headers.authorization).matchAll(/(\w+)="?([^", ]+)/g),
        ].map((m) => [m[1], m[2]]),
    );
    const mode = () => readFileSync("mode", "utf8").trim();
    const digest = hash(
        [
            hash("demo:lab:fixture"),
            "abc",
            fields.nc,
            fields.cnonce,
            "auth",
            hash("GET:" + req.url),
        ].join(":"),
    );
    if (!fields.response || fields.response !== digest || mode() === "deny") {
        res.writeHead(401, {
            "WWW-Authenticate": 'Digest realm="lab", nonce="abc", qop="auth"',
        }).end();
        return;
    }
    if (mode() === "forbidden") return res.writeHead(403).end();
    res.writeHead(200, {
        "Content-Type": "multipart/x-mixed-replace; boundary=frame",
    });
    const part = (type, body) => {
        res.write(
            "--frame\r\nContent-Type: " +
                type +
                "\r\nContent-Length: " +
                body.length +
                "\r\n\r\n",
        );
        res.write(body);
        res.write("\r\n");
    };
    const beat = () => part("text/plain", "Heartbeat");
    beat();
    let last = "";
    const timer = setInterval(() => {
        const cmd = mode();
        if (cmd === "hang") return;
        if (cmd === "drop") return res.destroy();
        beat();
        if (cmd === last || !/^event|^broken/.test(cmd)) return;
        last = cmd;
        if (cmd.includes(":") && Number(cmd.split(":")[1]) !== channel) return;
        const a = channel % 3 === 1,
            pair = channel % 3 !== 0;
        const main = a ? scene : ipc;
        const meta = {
            "EventBaseInfo.Code": a
                ? "CrossRegionDetection"
                : "CrossLineDetection",
            "EventBaseInfo.Action": "Start",
            Channel: channel - 1,
            RuleID: 1,
            EventID: ++sequence,
            CountInGroup: 1,
            "Object.Action": a ? "Stay" : "Appear",
            "Object.ObjectType": "Human",
        };
        if (a) meta.Action = "Cross";
        if (pair)
            Object.assign(meta, {
                "SceneImage.Offset": 0,
                "SceneImage.Length": main.length,
                "Object.Image.Offset": main.length,
                "Object.Image.Length": target.length,
            });
        part(
            "text/plain",
            Object.entries(meta)
                .map(([k, v]) => "Events[0]." + k + "=" + v)
                .join("\r\n"),
        );
        const data = Buffer.concat(pair ? [main, target] : [main]);
        if (cmd.startsWith("broken")) data[0] = 0;
        part("image/jpeg", data);
    }, 1000);
    res.on("close", () => clearInterval(timer));
}).listen(8072, process.env.TEST_BIND || "127.0.0.1");
