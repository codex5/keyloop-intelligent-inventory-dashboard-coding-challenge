"""Generate the infrastructure diagrams for docs/diagrams/*.svg (hand-laid-out SVG)."""
import os, sys
from html import escape

OUT = sys.argv[1]
os.makedirs(OUT, exist_ok=True)

BG = "#fbfbf2"; INK = "#13242e"; MUTED = "#4d5d66"
MAG = "#d6127e"; SEA = "#2b6f86"; BROWN = "#a8551b"; PURPLE = "#5b4a8b"
FONT = "Inter, 'Segoe UI', Helvetica, Arial, sans-serif"

KINDS = {
    "client": ("#ffffff", INK, "4 3"),
    "edge":   ("#d7eef5", SEA, None),
    "app":    ("#ffffff", INK, None),
    "job":    ("#ffffff", INK, "5 3"),
    "data":   ("#f6e4d2", BROWN, None),
    "ext":    ("#eeeeea", MUTED, "5 3"),
    "obs":    ("#ebe6f4", PURPLE, None),
}
STYLES = {  # colour, width, dash, marker
    "flow":  (INK, 1.6, None),
    "write": (MAG, 2.4, None),
    "read":  (SEA, 2.0, "7 5"),
    "repl":  (BROWN, 3.2, None),
    "obs":   (PURPLE, 1.6, "2 4"),
}


class D:
    def __init__(s, w, h, label):
        s.w, s.h, s.label, s.p = w, h, label, []

    def add(s, x):
        s.p.append(x)

    def text(s, x, y, t, size=13, weight=400, fill=INK, anchor="start", halo=False, italic=False):
        extra = f' style="paint-order:stroke;stroke:{BG};stroke-width:5px;stroke-linejoin:round"' if halo else ""
        it = ' font-style="italic"' if italic else ""
        s.add(f'<text x="{x}" y="{y}" font-size="{size}" font-weight="{weight}" fill="{fill}" text-anchor="{anchor}"{it}{extra}>{escape(t)}</text>')

    def box(s, x, y, w, h, title, sub=None, kind="app", port=None, sub2=None):
        fill, stroke, dash = KINDS[kind]
        d = f' stroke-dasharray="{dash}"' if dash else ""
        s.add(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="8" fill="{fill}" stroke="{stroke}" stroke-width="1.6"{d}/>')
        # text
        lines = 1 + (sub is not None) + (sub2 is not None)
        top = y + h / 2 - (lines - 1) * 8.5 + 5
        s.text(x + w / 2, top, title, 14, 700, anchor="middle")
        if sub:
            s.text(x + w / 2, top + 17, sub, 11.5, 400, MUTED, "middle")
        if sub2:
            s.text(x + w / 2, top + 34, sub2, 11.5, 400, MUTED, "middle")
        if port:
            pw = 9 + 7.2 * len(port)
            s.add(f'<rect x="{x + w - pw - 6}" y="{y - 10}" width="{pw}" height="20" rx="10" fill="{INK}"/>')
            s.text(x + w - pw / 2 - 6, y + 4, port, 11.5, 700, "#ffffff", "middle")

    def frame(s, x, y, w, h, label, color=INK):
        s.add(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="12" fill="none" stroke="{color}" stroke-width="1.2" stroke-dasharray="3 4"/>')
        s.text(x + 12, y + 18, label, 11.5, 600, color)

    def band(s, x, y, w, h, label):
        s.add(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="10" fill="#f1f1e4"/>')
        s.text(x + 12, y + 22, label, 12, 700, MUTED)

    def arrow(s, pts, style="flow", label=None, lx=None, ly=None, anchor="middle", both=False):
        col, wd, dash = STYLES[style]
        path = "M" + " L".join(f"{a},{b}" for a, b in pts)
        d = f' stroke-dasharray="{dash}"' if dash else ""
        mk = f' marker-end="url(#m-{style})"'
        if both:
            mk += f' marker-start="url(#s-{style})"'
        s.add(f'<path d="{path}" fill="none" stroke="{col}" stroke-width="{wd}"{d} stroke-linejoin="round"{mk}/>')
        if style == "repl":  # double line look
            s.add(f'<path d="{path}" fill="none" stroke="{BG}" stroke-width="1" stroke-linejoin="round"/>')
        if label:
            s.text(lx, ly, label, 11.5, 600, col if style != "flow" else INK, anchor, halo=True)

    def svg(s):
        defs = []
        for k, (col, wd, _) in STYLES.items():
            defs.append(f'<marker id="m-{k}" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" markerUnits="userSpaceOnUse" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z" fill="{col}"/></marker>')
            defs.append(f'<marker id="s-{k}" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" markerUnits="userSpaceOnUse" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z" fill="{col}"/></marker>')
        return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {s.w} {s.h}" width="{s.w}" height="{s.h}" '
                f'role="img" aria-label="{escape(s.label)}" font-family="{FONT}">'
                f'<defs>{"".join(defs)}</defs>'
                f'<rect width="{s.w}" height="{s.h}" rx="14" fill="{BG}"/>' + "".join(s.p) + "</svg>\n")


def legend(d, x, y, items):
    for i, (style, t) in enumerate(items):
        yy = y + i * 22
        d.arrow([(x, yy), (x + 40, yy)], style)
        d.text(x + 50, yy + 4, t, 11.5, 500, MUTED)


# ---------------------------------------------------------------- 1. production target
def production():
    d = D(1180, 430, "Target production architecture: browser loads the SPA from a CDN and calls the API through a TLS load balancer; stateless Laravel replicas write to the PostgreSQL primary and read from a replica; a scheduled job imports stock from the dealer management system; logs, metrics and traces go to an observability platform.")
    d.text(30, 38, "Target architecture (production)", 18, 800)
    d.text(30, 60, "Stateless API replicas behind a managed load balancer; writes to the primary, reads from replicas.", 12.5, 400, MUTED)
    d.box(30, 175, 160, 64, "Manager's browser", "Vue 3 SPA", "client")
    d.box(270, 95, 190, 64, "CDN / static hosting", "built SPA assets", "edge")
    d.box(270, 250, 190, 64, "Load balancer", "TLS termination", "edge")
    d.frame(530, 210, 230, 150, "API tier · N replicas")
    d.box(550, 238, 190, 50, "Laravel API", "nginx + PHP-FPM", "app")
    d.box(550, 296, 190, 50, "Laravel API", "stateless, tokens in DB", "app")
    d.box(860, 180, 200, 64, "PostgreSQL primary", "system of record", "data")
    d.box(860, 300, 200, 64, "Read replica(s)", "streaming replication", "data")
    d.box(530, 92, 230, 64, "Scheduled import job", "upsert stock by VIN", "job")
    d.box(860, 80, 200, 64, "Dealer management system", "stock system of record", "ext")
    d.box(270, 360, 190, 50, "Observability platform", "logs · metrics · traces", "obs")

    d.arrow([(190, 195), (230, 195), (230, 127), (270, 127)], "flow", "static assets", 222, 150, "end")
    d.arrow([(190, 220), (230, 220), (230, 282), (270, 282)], "flow", "/api · HTTPS", 222, 262, "end")
    d.arrow([(460, 282), (530, 282)], "flow", "round robin", 495, 274)
    d.arrow([(760, 245), (860, 212)], "write", "writes", 810, 220)
    d.arrow([(760, 320), (860, 332)], "read", "reads", 810, 318)
    d.arrow([(1060, 212), (1100, 212), (1100, 332), (1060, 332)], "repl", "WAL stream", 1106, 276, "start")
    d.arrow([(860, 112), (760, 124)], "flow", "pull feed", 810, 108)
    d.arrow([(645, 156), (645, 210)], "write", "upsert", 655, 188, "start")
    d.arrow([(530, 330), (500, 330), (500, 385), (460, 385)], "obs", "JSON logs, metrics, OTLP", 505, 404, "start")
    return d


# ---------------------------------------------------------------- 2. docker compose topology
def compose():
    d = D(1300, 760, "Docker Compose topology: 12 containers plus a one-off migrate job. Browser hits web on 8080, which proxies /api to the lb on 8088; lb round-robins over two Laravel API replicas; APIs write to db-primary, read from db-replica, use redis; scheduler imports from the mock DMS every minute; Prometheus scrapes through the lb, Grafana reads Prometheus and Jaeger, APIs send OTLP traces to Jaeger.")
    d.text(30, 38, "What docker compose up runs", 18, 800)
    d.text(30, 60, "12 containers + one-off migrate job, on one machine. Black pills are host ports.", 12.5, 400, MUTED)
    # zone bands
    d.band(20, 80, 175, 330, "Clients")
    d.band(210, 80, 430, 330, "Edge")
    d.band(655, 80, 260, 600, "Application")
    d.band(930, 80, 350, 330, "Data")
    d.band(965, 440, 315, 130, "External")
    d.band(210, 590, 430, 150, "Observability")

    d.box(35, 125, 145, 60, "Browser", "dashboard user", "client")
    d.box(35, 250, 145, 60, "curl / scripts", "API clients", "client")
    d.box(235, 120, 180, 70, "web", "nginx + Vue SPA", "edge", ":8080")
    d.box(445, 190, 175, 80, "lb", "nginx load balancer", "edge", ":8088", "20 req/s per IP")

    d.frame(670, 110, 230, 230, "api × 2  (--scale api=N)")
    d.box(685, 145, 200, 70, "api replica 1", "Laravel 13", "app", None, "nginx + PHP-FPM")
    d.box(685, 255, 200, 70, "api replica 2", "Laravel 13", "app", None, "nginx + PHP-FPM")
    d.box(685, 390, 200, 56, "migrate", "one-off: migrations + seed", "job")
    d.box(685, 478, 200, 60, "scheduler", "schedule:work", "app")

    d.box(1000, 110, 220, 56, "redis", "cache + shared metric counters", "data")
    d.box(1000, 190, 220, 60, "db-replica", "PostgreSQL 17 · hot standby", "data")
    d.box(1000, 285, 220, 60, "db-primary", "PostgreSQL 17 · all writes", "data", ":5433")
    d.box(1000, 478, 220, 60, "dms", "mock dealer system", "ext", ":8090")

    d.box(235, 640, 160, 60, "grafana", "dashboards", "obs", ":3300")
    d.box(445, 640, 175, 60, "prometheus", "scrape every 10 s", "obs", ":9090")
    d.box(685, 640, 200, 60, "jaeger", "OpenTelemetry traces", "obs", ":16686")

    # client traffic
    d.arrow([(180, 155), (235, 155)], "flow")
    d.arrow([(325, 190), (325, 215), (445, 215)], "flow", "/api, /health", 385, 208)
    d.arrow([(180, 280), (420, 280), (420, 250), (445, 250)], "flow", "direct API", 300, 274)
    # lb -> replicas
    d.arrow([(620, 230), (645, 230), (645, 180), (685, 180)], "flow")
    d.arrow([(645, 230), (645, 290), (685, 290)], "flow")
    d.text(590, 300, "round robin,", 11.5, 600, INK, "middle", True)
    d.text(590, 315, "retry on error", 11.5, 600, INK, "middle", True)
    # api -> data
    d.arrow([(900, 138), (1000, 138)], "flow", "cache, metrics", 950, 131)
    d.arrow([(900, 220), (1000, 220)], "read", "SELECT", 950, 213)
    d.arrow([(900, 315), (1000, 315)], "write", "INSERT / UPDATE", 950, 308)
    d.arrow([(1220, 300), (1250, 300), (1250, 235), (1220, 235)], "repl")
    d.text(1257, 262, "sync", 11.5, 700, BROWN, "start", True)
    d.text(1257, 277, "WAL", 11.5, 700, BROWN, "start", True)
    # jobs -> primary (write bus)
    d.arrow([(885, 418), (950, 418), (950, 330), (1000, 330)], "write", "schema + seed", 958, 400, "start")
    d.arrow([(885, 492), (950, 492), (950, 418)], "write")
    d.text(958, 472, "upsert by VIN", 11.5, 600, MAG, "start", True)
    d.arrow([(885, 525), (1000, 525)], "flow", "GET stock · every min", 942, 552)
    # observability
    d.arrow([(532, 640), (532, 270)], "obs", "scrape /metrics", 540, 450, "start")
    d.arrow([(395, 670), (445, 670)], "obs")
    d.arrow([(315, 700), (315, 725), (785, 725), (785, 700)], "obs", "trace search", 560, 721)
    d.arrow([(675, 340), (675, 670), (685, 670)], "obs", "OTLP traces", 668, 600, "end")

    legend(d, 960, 600, [("write", "writes (primary only)"), ("read", "reads (replica)"),
                         ("repl", "synchronous streaming replication"), ("obs", "telemetry"),
                         ("flow", "requests / calls")])
    return d


# ---------------------------------------------------------------- 3. startup order
def startup():
    d = D(1240, 380, "Start-up order driven by health checks: db-primary healthy; then db-replica and redis healthy; then migrate runs once and exits 0; then api replicas, scheduler and dms start; lb waits for healthy api; web waits for lb. Observability containers start independently.")
    d.text(30, 38, "Start-up order (health-check gated)", 18, 800)
    d.text(30, 60, "Each stage waits for the condition on the arrow before it starts, so replicas never race on the schema.", 12.5, 400, MUTED)
    stages = [
        ("1", [("db-primary", "postgres 17", "data")]),
        ("2", [("db-replica", "pg_basebackup", "data"), ("redis", "", "data")]),
        ("3", [("migrate", "migrate + seed, exit", "job")]),
        ("4", [("api × 2", "/health/ready", "app"), ("scheduler", "+ dms mock", "app")]),
        ("5", [("lb", "nginx", "edge")]),
        ("6", [("web", "nginx + SPA", "edge")]),
    ]
    conds = ["healthy", "healthy", "exited 0", "api healthy", "healthy"]
    x, w, gap = 30, 150, 50
    xs = []
    for i, (n, items) in enumerate(stages):
        cx = x + i * (w + gap)
        xs.append(cx)
        d.add(f'<circle cx="{cx + 14}" cy="98" r="12" fill="{INK}"/>')
        d.text(cx + 14, 102.5, n, 12, 700, "#fff", "middle")
        for j, (t, sub, k) in enumerate(items):
            d.box(cx, 130 + j * 82, w, 64, t, sub or None, k)
    for i, c in enumerate(conds):
        a = xs[i] + w
        b = xs[i + 1]
        d.arrow([(a, 162), (b, 162)], "flow")
        d.text((a + b) / 2, 150, c, 10.5, 700, SEA, "middle", True)
    # observability strip
    d.add(f'<rect x="30" y="310" width="{xs[-1] + w - 30}" height="46" rx="8" fill="#ebe6f4" stroke="{PURPLE}" stroke-width="1.2"/>')
    d.text(46, 338, "In parallel, no gate:", 12.5, 700, PURPLE)
    d.text(190, 338, "jaeger (started before api so traces have a target) · prometheus · grafana", 12.5, 500, INK)
    return d


# ---------------------------------------------------------------- 4. read / write path
def readwrite():
    d = D(1180, 560, "Read and write path: logging an action goes lb to api to db-primary; the primary waits until the replica has applied the WAL (synchronous_commit remote_apply) before confirming; the following dashboard read goes to db-replica and already sees the new action.")
    d.text(30, 38, "Write, replicate, read: why the dashboard is never stale", 18, 800)
    d.text(30, 60, "synchronous_commit = remote_apply: the primary confirms a write only after the replica has applied it.", 12.5, 400, MUTED)
    lanes = [("Browser", "client"), ("lb", "edge"), ("api replica", "app"), ("db-primary", "data"), ("db-replica", "data")]
    lx = [110, 330, 550, 790, 1030]
    for (t, k), x in zip(lanes, lx):
        d.box(x - 80, 82, 160, 44, t, None, k)
        d.add(f'<line x1="{x}" y1="126" x2="{x}" y2="535" stroke="{MUTED}" stroke-width="1" stroke-dasharray="3 4"/>')

    def msg(y, a, b, style, label):
        xa, xb = lx[a], lx[b]
        off = 6 if xb > xa else -6
        d.arrow([(xa + off, y), (xb - off, y)], style, label, (xa + xb) / 2, y - 7)

    d.text(30, 160, "Log action", 12, 800, MAG)
    msg(178, 0, 1, "flow", "POST /actions · Idempotency-Key")
    msg(206, 1, 2, "flow", "round robin")
    msg(234, 2, 3, "write", "BEGIN · INSERT vehicle_action")
    msg(262, 3, 4, "repl", "stream WAL")
    msg(290, 4, 3, "repl", "applied (remote_apply)")
    msg(318, 3, 2, "write", "COMMIT ok")
    msg(346, 2, 0, "flow", "201 Created")

    d.add(f'<line x1="30" y1="372" x2="1150" y2="372" stroke="{MUTED}" stroke-width="0.8"/>')
    d.text(30, 398, "Refresh dashboard", 12, 800, SEA)
    msg(416, 0, 1, "flow", "GET /vehicles?aging=1")
    msg(444, 1, 2, "flow", "any replica")
    msg(472, 2, 4, "read", "SELECT … (read connection)")
    msg(500, 4, 2, "read", "rows include the new action")
    msg(528, 2, 0, "flow", "200 OK")
    return d


# ---------------------------------------------------------------- 5. observability
def observability():
    d = D(1180, 420, "Observability: each API replica writes JSON logs with request_id to stderr, increments metric counters in redis, and exports OTLP spans to Jaeger. Prometheus scrapes /metrics through the lb every 10 seconds; Grafana shows the Smart Inventory dashboard from Prometheus and links traces from Jaeger.")
    d.text(30, 38, "Logs, metrics and traces", 18, 800)
    d.text(30, 60, "Counters live in Redis so every replica reports the same totals, whichever one Prometheus reaches.", 12.5, 400, MUTED)
    d.frame(30, 90, 250, 230, "api × 2")
    d.box(50, 125, 210, 80, "api replica 1", "RequestContext · Metrics", "app", None, "Tracing (OTel SDK)")
    d.box(50, 225, 210, 80, "api replica 2", "RequestContext · Metrics", "app", None, "Tracing (OTel SDK)")
    d.box(380, 90, 200, 60, "redis", "shared counters", "data")
    d.box(380, 190, 200, 60, "lb  /metrics", "any replica answers", "edge", ":8088")
    d.box(680, 190, 190, 60, "prometheus", "scrape every 10 s", "obs", ":9090")
    d.box(950, 190, 200, 60, "grafana", "Smart Inventory dashboard", "obs", ":3300")
    d.box(680, 320, 190, 60, "jaeger", "service smart-inventory-api", "obs", ":16686")
    d.box(380, 340, 200, 56, "docker logs", "JSON lines on stderr", "ext")

    d.arrow([(280, 120), (380, 120)], "flow", "INCR / HINCRBY", 330, 113)
    d.arrow([(380, 238), (280, 238)], "flow", "GET /metrics", 330, 231)
    d.arrow([(680, 220), (580, 220)], "obs", "pull", 630, 213)
    d.arrow([(950, 220), (870, 220)], "obs", "PromQL", 910, 213)
    d.arrow([(280, 300), (330, 300), (330, 368), (380, 368)], "flow", "request_id, trace_id", 335, 330, "start")
    d.arrow([(280, 315), (300, 315), (300, 405), (640, 405), (640, 350), (680, 350)], "obs", "OTLP / HTTP · span per request + per SQL query", 650, 398, "start")
    d.arrow([(1050, 250), (1050, 350), (870, 350)], "obs", "trace lookup", 1058, 300, "start")
    d.text(1150, 160, "RED per route · logins · actions logged", 11.5, 500, MUTED, "end")
    d.text(1150, 176, "DMS imports · aging stock per dealership", 11.5, 500, MUTED, "end")
    return d


for name, fn in [("01-production-architecture", production), ("02-docker-compose-topology", compose),
                 ("03-startup-order", startup), ("04-read-write-path", readwrite),
                 ("05-observability", observability)]:
    with open(os.path.join(OUT, name + ".svg"), "w") as f:
        f.write(fn().svg())
    print("wrote", name)
