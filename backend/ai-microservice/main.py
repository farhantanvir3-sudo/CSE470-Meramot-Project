"""
Meramot AI Diagnostic, Suggestion & Summary Microservice
CSE 470: Software Engineering (Section 06) — Group 6
Unified Model: Google Gemini 4 Helium (`gemini-4-helium`)
Features: R10 (AI Diagnostic Chat), R13 (Fault Summarizer), AI Model Match,
          Banglish/Bengali/English Auto Issue Classifier & Vendor AI Service Suggestions
Assigned Lead: Farhan Tanvir [22299179]
"""

import json
import os
import re
import time
from datetime import datetime, timedelta, timezone
from typing import Any, Dict, List, Optional, Tuple
try:
    from zoneinfo import ZoneInfo
except Exception:  # pragma: no cover
    ZoneInfo = None
import requests
from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware
from pydantic import BaseModel
from dotenv import load_dotenv

load_dotenv()

app = FastAPI(
    title="Meramot AI Diagnostic Microservice",
    description="Dedicated FastAPI microservice powered by Google Gemini 4 Helium providing diagnostic chat, hardware fault summarization, model matching, issue classification, and vendor service suggestions.",
    version="3.0.0",
)

app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)


class ChatTurn(BaseModel):
    role: str
    text: str


class SummarizeRequest(BaseModel):
    device_type: Optional[str] = "Electronic Device"
    brand: Optional[str] = "Generic"
    model_name: Optional[str] = "Device"
    issue_title: Optional[str] = "Hardware Fault"
    issue_description: Optional[str] = ""
    issue_category: Optional[str] = ""


class SummarizeResponse(BaseModel):
    status: str
    provider: str = "fastapi-heuristic"
    model_name: str = "meramot-hardware-triage-v2"
    summary: str
    suspected_faults: List[str]
    suggested_parts: List[str]
    risk_level: str = "MEDIUM"
    estimated_bench_time_hours: float
    estimated_cost_min: float = 800.0
    estimated_cost_max: float = 3500.0
    quota_exceeded: bool = False
    quota_message: Optional[str] = None
    reset_at: Optional[str] = None
    retry_after_seconds: Optional[int] = None


class DiagnosticChatRequest(BaseModel):
    session_id: Optional[str] = "session-default"
    device_category: str = "Laptop"
    user_message: str
    history: Optional[List[ChatTurn]] = None
    system_prompt: Optional[str] = None
    prompt_text: Optional[str] = None
    max_output_tokens: Optional[int] = None


class DiagnosticChatResponse(BaseModel):
    status: str
    provider: str = "fastapi-heuristic"
    model_name: str = "meramot-hardware-triage-v2"
    reply: str
    is_repair_booking_recommended: bool = True
    possible_causes: List[str] = []
    quota_exceeded: bool = False
    quota_message: Optional[str] = None
    reset_at: Optional[str] = None
    retry_after_seconds: Optional[int] = None


class SuggestModelRequest(BaseModel):
    brand: Optional[str] = ""
    model: Optional[str] = ""
    deeperSearch: bool = False
    deviceType: Optional[str] = None


class ClassifyIssueRequest(BaseModel):
    problem: str


class SuggestVendorServicesRequest(BaseModel):
    specialties: List[str] = []
    existingServiceNames: List[str] = []


def _is_real_key(val: Optional[str]) -> bool:
    if not val:
        return False
    cleaned = val.strip()
    if not cleaned or cleaned.startswith("your_") or cleaned.lower() in {"placeholder", "none", "test"}:
        return False
    return len(cleaned) >= 16


def _strip_json_fences(raw: str) -> str:
    text = (raw or "").strip()
    text = re.sub(r"^```(?:json)?\s*", "", text, flags=re.IGNORECASE)
    text = re.sub(r"\s*```$", "", text)
    return text.strip()


DEFAULT_QUOTA_MESSAGE = (
    "Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier. "
    "Free-tier RPD limits reset at Midnight Pacific Time; you can retry later or update GEMINI_API_KEY."
)


def _is_quota_error_response(resp: requests.Response) -> bool:
    if resp.status_code == 429:
        return True
    if resp.status_code >= 400:
        body_lower = (resp.text or "").lower()
        return "resource_exhausted" in body_lower or "quota" in body_lower or "rate limit" in body_lower
    return False


_PRIMARY_COOLDOWN_UNTIL = 0.0
_PRIMARY_COOLDOWN_REASON = ""


def _compute_quota_reset(resp: requests.Response) -> Dict[str, Any]:
    now_utc = datetime.now(timezone.utc)
    retry_secs: Optional[int] = None
    is_daily = False
    is_per_minute = False

    try:
        j = resp.json()
    except Exception:
        j = {}

    details = ((j or {}).get("error") or {}).get("details") or []
    if isinstance(details, list):
        for item in details:
            if not isinstance(item, dict):
                continue
            t = str(item.get("@type", ""))
            if "RetryInfo" in t and item.get("retryDelay"):
                m = re.search(r"([\d.]+)\s*s", str(item.get("retryDelay")), re.IGNORECASE)
                if m:
                    retry_secs = int(-(-float(m.group(1)) // 1))
            if "QuotaFailure" in t and isinstance(item.get("violations"), list):
                for v in item["violations"]:
                    if not isinstance(v, dict):
                        continue
                    q = f"{v.get('quotaId', '')} {v.get('quotaMetric', '')}".lower()
                    if "perday" in q or "daily" in q:
                        is_daily = True
                    elif "perminute" in q or "minute" in q:
                        is_per_minute = True

    if retry_secs is None and resp.headers.get("Retry-After"):
        hdr = resp.headers.get("Retry-After", "").strip()
        if hdr.isdigit():
            retry_secs = max(1, int(hdr))

    lower_body = (resp.text or "").lower()
    if "perday" in lower_body or "daily" in lower_body:
        is_daily = True
    elif not is_daily and ("perminute" in lower_body or "tokensperminute" in lower_body):
        is_per_minute = True

    if is_daily or (retry_secs is None and not is_per_minute):
        if ZoneInfo is not None:
            try:
                la = ZoneInfo("America/Los_Angeles")
                la_now = now_utc.astimezone(la)
                next_midnight_la = (la_now + timedelta(days=1)).replace(hour=0, minute=0, second=0, microsecond=0)
                reset_utc = next_midnight_la.astimezone(timezone.utc)
                return {
                    "reset_at": reset_utc.isoformat(),
                    "retry_after_seconds": max(60, int((reset_utc - now_utc).total_seconds())),
                    "quota_reason": "daily_quota",
                }
            except Exception:
                pass
        la_fallback = timezone(timedelta(hours=-8))
        la_now = now_utc.astimezone(la_fallback)
        reset_utc = ((la_now + timedelta(days=1)).replace(hour=0, minute=0, second=0, microsecond=0)).astimezone(timezone.utc)
        return {
            "reset_at": reset_utc.isoformat(),
            "retry_after_seconds": max(60, int((reset_utc - now_utc).total_seconds())),
            "quota_reason": "daily_quota",
        }

    wait_secs = max(15, retry_secs or 60)
    reset_utc = now_utc + timedelta(seconds=wait_secs)
    return {
        "reset_at": reset_utc.isoformat(),
        "retry_after_seconds": wait_secs,
        "quota_reason": "rate_limit",
    }


def _call_gemini_with_status(
    system_prompt: str,
    contents: List[Dict[str, Any]],
    expect_json: bool = False,
    temperature: Optional[float] = None,
    max_output_tokens: Optional[int] = None,
) -> Tuple[Optional[Tuple[str, str]], bool]:
    res, qe, _ = _call_gemini_with_quota(
        system_prompt,
        contents,
        expect_json=expect_json,
        temperature=temperature,
        max_output_tokens=max_output_tokens,
    )
    return res, qe


def _call_gemini_with_quota(
    system_prompt: str,
    contents: List[Dict[str, Any]],
    expect_json: bool = False,
    temperature: Optional[float] = None,
    max_output_tokens: Optional[int] = None,
) -> Tuple[Optional[Tuple[str, str]], bool, Optional[Dict[str, Any]]]:
    """
    Call Google Gemini REST API (`gemini-4-helium` primary with `thinkingLevel`,
    never sending `thinking_budget`, falling back to `gemini-3.5-flash-lite`)
    with per-feature `maxOutputTokens` and a cooldown circuit breaker.
    Returns ((text, model_name), quota_exceeded, reset_meta).
    """
    global _PRIMARY_COOLDOWN_UNTIL, _PRIMARY_COOLDOWN_REASON

    api_key = os.getenv("GEMINI_API_KEY", "").strip()
    if not _is_real_key(api_key):
        return None, False, None

    primary_model = os.getenv("GEMINI_MODEL", "gemini-4-helium").strip() or "gemini-4-helium"
    fallback_model = os.getenv("GEMINI_FALLBACK_MODEL", "gemini-3.5-flash-lite").strip() or "gemini-3.5-flash-lite"
    api_version = os.getenv("GEMINI_API_VERSION", "v1beta").strip() or "v1beta"
    thinking_level = os.getenv("GEMINI_THINKING_LEVEL", "minimal").strip().lower() or "minimal"
    if thinking_level not in {"minimal", "low", "medium", "high", "xhigh"}:
        thinking_level = "minimal"

    now = time.time()
    skip_primary = bool(fallback_model and fallback_model != primary_model and now < _PRIMARY_COOLDOWN_UNTIL)

    if skip_primary:
        candidates = [fallback_model]
    else:
        candidates = [primary_model]
        if fallback_model and fallback_model != primary_model:
            candidates.append(fallback_model)

    saw_quota_exhaustion = False
    last_reset_meta: Optional[Dict[str, Any]] = None

    for model_name in candidates:
        is_gen4 = model_name.startswith("gemini-4") or "helium" in model_name.lower()
        attempt_configs: List[Dict[str, Any]] = []

        gen_cfg: Dict[str, Any] = {}
        if is_gen4:
            gen_cfg["thinkingConfig"] = {"thinkingLevel": thinking_level}
        elif temperature is not None:
            gen_cfg["temperature"] = temperature
        if expect_json:
            gen_cfg["responseMimeType"] = "application/json"
        if max_output_tokens is not None and max_output_tokens > 0:
            gen_cfg["maxOutputTokens"] = max_output_tokens
        attempt_configs.append(gen_cfg)

        # If temperature caused issues on non-gen4, retry clean
        if not is_gen4 and temperature is not None:
            clean_cfg: Dict[str, Any] = {}
            if expect_json:
                clean_cfg["responseMimeType"] = "application/json"
            if max_output_tokens is not None and max_output_tokens > 0:
                clean_cfg["maxOutputTokens"] = max_output_tokens
            attempt_configs.append(clean_cfg)

        req_timeout = 18.0 if is_gen4 else 12.0

        for cfg in attempt_configs:
            url = f"https://generativelanguage.googleapis.com/{api_version}/models/{model_name}:generateContent"
            body: Dict[str, Any] = {
                "systemInstruction": {"parts": [{"text": system_prompt}]},
                "contents": contents,
            }
            if cfg:
                body["generationConfig"] = cfg

            try:
                resp = requests.post(
                    url,
                    headers={
                        "Content-Type": "application/json",
                        "x-goog-api-key": api_key,
                    },
                    json=body,
                    timeout=req_timeout,
                )
                if resp.status_code == 200:
                    data = resp.json()
                    parts = (
                        data.get("candidates", [{}])[0]
                        .get("content", {})
                        .get("parts", [])
                    )
                    text = "".join(
                        str(p.get("text", ""))
                        for p in parts
                        if isinstance(p, dict) and p.get("text")
                    ).strip()
                    if text:
                        return (text, model_name), False, None
                if _is_quota_error_response(resp):
                    saw_quota_exhaustion = True
                    last_reset_meta = _compute_quota_reset(resp)
                    if model_name == primary_model:
                        _PRIMARY_COOLDOWN_UNTIL = time.time() + 180.0
                        _PRIMARY_COOLDOWN_REASON = "quota"
                    break
                if resp.status_code == 400:
                    continue
                if resp.status_code in {404, 503}:
                    if model_name == primary_model:
                        _PRIMARY_COOLDOWN_UNTIL = time.time() + 90.0
                        _PRIMARY_COOLDOWN_REASON = "unavailable"
                    break
                break
            except Exception:
                if model_name == primary_model:
                    _PRIMARY_COOLDOWN_UNTIL = time.time() + 90.0
                    _PRIMARY_COOLDOWN_REASON = "unavailable"
                break

    if skip_primary and saw_quota_exhaustion and _PRIMARY_COOLDOWN_REASON == "quota":
        return None, True, last_reset_meta

    return None, saw_quota_exhaustion, (last_reset_meta if saw_quota_exhaustion else None)


def _call_gemini(
    system_prompt: str,
    contents: List[Dict[str, Any]],
    expect_json: bool = False,
    temperature: Optional[float] = None,
    max_output_tokens: Optional[int] = None,
) -> Optional[Tuple[str, str]]:
    result, _ = _call_gemini_with_status(
        system_prompt,
        contents,
        expect_json=expect_json,
        temperature=temperature,
        max_output_tokens=max_output_tokens,
    )
    return result


def _heuristic_triage(payload: SummarizeRequest) -> SummarizeResponse:
    text = f"{payload.issue_title or ''} {payload.issue_description or ''} {payload.issue_category or ''}".lower()
    device = (payload.device_type or "Device").strip()
    brand = (payload.brand or "Brand").strip()
    model = (payload.model_name or "Model").strip()

    suspected: List[str] = []
    parts: List[str] = []

    rules = [
        (
            ["screen", "display", "oled", "lcd", "crack", "shatter", "flicker", "green line", "touch", "digitizer", "black screen", "bhengeche", "dag"],
            "Display Panel / Digitizer Flex or Backlight Driver Degradation",
            "OEM OLED/IPS Display & Digitizer Assembly + Frame Adhesive Seal",
            2.0, "MEDIUM", 2200.0, 8500.0,
        ),
        (
            ["battery", "drain", "swollen", "bulge", "shut down", "percentage", "fast drain"],
            "Lithium-Polymer Cell Cycle Exhaustion / High Internal Impedance",
            "Zero-Cycle Replacement Battery Pack + BMS Calibration",
            1.2, "LOW", 1200.0, 4200.0,
        ),
        (
            ["charg", "port", "usb", "type-c", "lightning", "not charging", "slow charg", "cable", "charge hoy na"],
            "Charging Daughterboard Wear / USB-C PD Controller (Tristar/PMIC) Fault",
            "Charging Port Flex Assembly / USB-C PD Controller IC",
            1.8, "MEDIUM", 950.0, 3200.0,
        ),
        (
            ["water", "liquid", "rain", "spill", "tea", "coffee", "corrosion", "submerg", "wet", "pani"],
            "Multi-Rail PCB Liquid Ingress, Electrolytic Trace Corrosion & Short",
            "Ultrasonic Isopropyl Bath + Corroded SMD Capacitor/Resistor Array",
            4.0, "HIGH", 2500.0, 7500.0,
        ),
        (
            ["dead", "no power", "won't turn on", "not turning on", "short", "mosfet", "motherboard", "logic board", "vrm"],
            "Primary Power Rail (PPVDD_MAIN / Vcore) Short or PMIC Failure",
            "DC-DC Buck MOSFET / Power Management IC + Micro-Soldering Rework",
            4.5, "HIGH", 3000.0, 9500.0,
        ),
        (
            ["overheat", "thermal", "fan", "loud", "throttl", "hot", "garam"],
            "Heatsink Fin Obstruction, Dried TIM Paste, or Cooling Fan Bearing Wear",
            "High-Conductivity Thermal Paste/Pads + Cooling Fan Module",
            1.5, "LOW", 800.0, 2600.0,
        ),
        (
            ["keyboard", "key", "trackpad", "touchpad", "typing", "sticky", "button kaj kore na"],
            "Keyboard Membrane Matrix Oxidation / Trackpad Ribbon Fault",
            "Palmrest/Scissor-Switch Keyboard Assembly + Trackpad Flex",
            2.2, "MEDIUM", 1800.0, 5200.0,
        ),
        (
            ["hinge", "frame", "back glass", "housing", "broken body", "lid"],
            "Chassis Standoff Fracture & Torque Hinge Seizure",
            "Left/Right Torque Hinge Pair + Brass Insert Epoxy Reinforcement",
            2.5, "MEDIUM", 1600.0, 4500.0,
        ),
        (
            ["speaker", "mic", "audio", "sound", "earpiece", "no voice", "crackling", "awaz"],
            "Acoustic Transducer Torn Diaphragm or Audio Codec IC Cold Joint",
            "Earpiece/Loudspeaker Module + MEMS Microphone Flex",
            1.5, "LOW", 850.0, 2900.0,
        ),
        (
            ["camera", "blur", "focus", "lens", "face id", "ois", "front cam"],
            "Camera OIS Actuator Failure / Cracked Sapphire Lens Cover",
            "Rear/Front Camera Sensor Module + Optical Lens Glass",
            1.5, "MEDIUM", 1500.0, 6200.0,
        ),
        (
            ["ssd", "hard drive", "boot", "bios", "blue screen", "bsod", "stuck on logo", "bootloop", "os"],
            "NAND Storage Bad Sectors / Bootloader Firmware or RAM Instability",
            "NVMe SSD Replacement / SPI BIOS Re-Flash & OS Recovery",
            2.5, "MEDIUM", 1200.0, 5800.0,
        ),
        (
            ["hdmi", "no signal", "console", "ps5", "xbox", "gpu", "artifact"],
            "HDMI 2.1 Port Pin Shear / Display Retimer IC Failure",
            "HDMI 2.1 Connector Socket + Display Retimer IC",
            3.0, "HIGH", 2200.0, 6500.0,
        ),
    ]

    matched_max_hours = 0.0
    total_min = 0.0
    total_max = 0.0
    risk_rank = {"LOW": 1, "MEDIUM": 2, "HIGH": 3}
    highest_risk = "LOW"

    for keywords, fault_label, part_label, hrs, r_level, c_min, c_max in rules:
        if any(k in text for k in keywords):
            suspected.append(fault_label)
            parts.append(part_label)
            matched_max_hours = max(matched_max_hours, hrs)
            total_min += c_min
            total_max += c_max
            if risk_rank[r_level] > risk_rank[highest_risk]:
                highest_risk = r_level

    if not suspected:
        suspected.append("Intermittent Board-Level Component Fatigue / Connector Oxidation")
        parts.append("Bench Multimeter & Thermal Camera Diagnostic + Flex Reseat")
        bench_hours = 2.0
        risk = "MEDIUM"
        cost_min = 800.0
        cost_max = 3000.0
    else:
        bench_hours = round(min(matched_max_hours + 0.5 * (len(suspected) - 1), 8.0), 1)
        risk = highest_risk
        cost_min = round(total_min * 0.85, -1)
        cost_max = round(total_max, -1)

    summary = (
        f"{brand} {model} ({device}) reported with '{payload.issue_title}'. "
        f"Automated bench triage flags {len(suspected)} primary fault vector(s): {'; '.join(suspected[:2])}. "
        f"Estimated bench diagnostic & rework window: ~{bench_hours} hrs ({risk} complexity)."
    )

    return SummarizeResponse(
        status="success",
        provider="fastapi-heuristic",
        model_name="meramot-hardware-triage-v2",
        summary=summary,
        suspected_faults=suspected,
        suggested_parts=parts,
        risk_level=risk,
        estimated_bench_time_hours=bench_hours,
        estimated_cost_min=cost_min,
        estimated_cost_max=cost_max,
    )


@app.get("/")
def health_check():
    return {
        "service": "Meramot AI Microservice",
        "status": "operational",
        "course": "CSE 470 Software Engineering",
        "lead_developer": "Farhan Tanvir [22299179]",
        "primary_model": os.getenv("GEMINI_MODEL", "gemini-4-helium"),
        "fallback_model": os.getenv("GEMINI_FALLBACK_MODEL", "gemini-3.5-flash-lite"),
        "thinking_level": os.getenv("GEMINI_THINKING_LEVEL", "low"),
        "gemini_configured": _is_real_key(os.getenv("GEMINI_API_KEY")),
        "supported_features": [
            "R10 (Multi-Turn AI Diagnostic Chat)",
            "R13 (Banglish/Bengali/English Hardware Fault Summarizer)",
            "Live Device Model Match & Spec Auto-Fill",
            "Auto Issue Category Classifier",
            "Vendor AI Service Suggestions",
        ],
    }


@app.post("/api/ai/summarize-request", response_model=SummarizeResponse)
def summarize_repair_request(payload: SummarizeRequest):
    """
    Feature R13: Gemini 4 Helium AI Request Summary & Hardware Triage
    Translates Banglish / Bengali / English descriptions into technician-ready English summary + JSON triage.
    """
    system_prompt = (
        "You are a senior electronics repair & micro-soldering triage engineer in Bangladesh. "
        "Customers frequently describe faults in English, Bengali script, or Banglish (Bengali in Latin script). "
        "Translate and synthesize their report into crisp, professional English technical triage.\n"
        "Return STRICT JSON ONLY with these exact keys:\n"
        "- summary (string: concise technical summary including '**Device:** ...', '**Category:** ...', and '**Reported Problem:** ...')\n"
        "- suspected_faults (array of 2-3 specific component fault strings)\n"
        "- suggested_parts (array of 1-3 replacement parts/diagnostic steps)\n"
        "- risk_level ('LOW' | 'MEDIUM' | 'HIGH')\n"
        "- estimated_bench_time_hours (number)\n"
        "- estimated_cost_min (number in BDT)\n"
        "- estimated_cost_max (number in BDT)"
    )
    user_prompt = (
        f"Device Type: {payload.device_type}\n"
        f"Brand: {payload.brand}\n"
        f"Model: {payload.model_name}\n"
        f"Issue Category: {payload.issue_category}\n"
        f"Issue Title: {payload.issue_title}\n"
        f"User Description: {payload.issue_description}"
    )

    gem, quota_exceeded, reset_meta = _call_gemini_with_quota(
        system_prompt,
        [{"role": "user", "parts": [{"text": user_prompt}]}],
        expect_json=True,
        temperature=0.2,
        max_output_tokens=650,
    )
    if gem is not None:
        raw_text, used_model = gem
        try:
            data = json.loads(_strip_json_fences(raw_text))
            fallback = _heuristic_triage(payload)
            return SummarizeResponse(
                status="success",
                provider="gemini-helium",
                model_name=used_model,
                summary=str(data.get("summary", "")).strip() or fallback.summary,
                suspected_faults=list(data.get("suspected_faults") or fallback.suspected_faults),
                suggested_parts=list(data.get("suggested_parts") or fallback.suggested_parts),
                risk_level=str(data.get("risk_level", fallback.risk_level)).upper(),
                estimated_bench_time_hours=float(data.get("estimated_bench_time_hours", fallback.estimated_bench_time_hours)),
                estimated_cost_min=float(data.get("estimated_cost_min", fallback.estimated_cost_min)),
                estimated_cost_max=float(data.get("estimated_cost_max", fallback.estimated_cost_max)),
            )
        except Exception:
            pass

    fallback = _heuristic_triage(payload)
    if quota_exceeded:
        fallback.quota_exceeded = True
        fallback.quota_message = DEFAULT_QUOTA_MESSAGE
        if reset_meta:
            fallback.reset_at = reset_meta.get("reset_at")
            fallback.retry_after_seconds = reset_meta.get("retry_after_seconds")
    return fallback


@app.post("/api/ai/chat", response_model=DiagnosticChatResponse)
def diagnostic_chat(payload: DiagnosticChatRequest):
    """
    Feature R10: Multi-turn AI-Powered Repair Diagnostic Conversational Consultant
    """
    user_query = payload.user_message.strip()
    today_label = datetime.now().strftime("%B %d, %Y")
    default_system_prompt = (
        f"You are Mistri AI, a repair diagnostic assistant for Meramot in Bangladesh. Current Date: {today_label}.\n\n"
        "Mode 0 — Direct Questions: If the user asks a direct price, store stock, spec, compatibility, upgradeability, or technical question without reporting damage on their own device or requesting a draft, answer ONLY that question naturally in 2-4 sentences (do NOT use '1. Likely issue:', do NOT say a currently released device is unreleased, and NEVER treat action/browse phrases like 'show the listings', 'cheapest one', or 'order it' as spare part names — inherit the active device and component from conversation history).\n\n"
        "Diagnostic Mode:\n"
        "- Help users describe device issues clearly and suggest likely causes & safe next steps\n"
        "- If there is smoke, sparks, swelling battery, burning smell, or electric shock risk, tell the user to stop using the device immediately\n"
        "- Keep replies concise, practical, and user-friendly; do not use Markdown headings (#) or backticks\n"
        "- On initial diagnostic turns, use structured numbered sections:\n"
        "  1. **Likely issue:** [short description of issue]\n"
        "  2. **What you can try now:**\n  - [safe step bullet list]\n"
        "  3. **Recommended next step:** [clear guidance to review the repair draft or compare workshops on Meramot]"
    )
    active_system_prompt = (payload.system_prompt or "").strip() or default_system_prompt

    contents: List[Dict[str, Any]] = []
    if payload.history:
        for turn in payload.history[-20:]:
            text = (turn.text or "").strip()
            if not text:
                continue
            role = "model" if turn.role.lower() in {"assistant", "ai", "model"} else "user"
            contents.append({"role": role, "parts": [{"text": text}]})

    turn_text = (payload.prompt_text or "").strip() or f"[Device Category: {payload.device_category}]\n{user_query}"
    if not contents or contents[-1]["role"] != "user" or contents[-1]["parts"][0]["text"] != user_query:
        contents.append({
            "role": "user",
            "parts": [{"text": turn_text}],
        })
    else:
        contents[-1]["parts"] = [{"text": turn_text}]

    triage = _heuristic_triage(
        SummarizeRequest(
            device_type=payload.device_category,
            brand=payload.device_category,
            model_name="Device",
            issue_title=user_query[:80],
            issue_description=user_query,
        )
    )

    out_tokens = payload.max_output_tokens if (payload.max_output_tokens and payload.max_output_tokens > 0) else 2200
    gem, quota_exceeded, reset_meta = _call_gemini_with_quota(
        active_system_prompt,
        contents,
        expect_json=False,
        temperature=0.35 if payload.system_prompt else 0.4,
        max_output_tokens=out_tokens,
    )
    if gem is not None:
        reply_text, used_model = gem
        return DiagnosticChatResponse(
            status="success",
            provider="gemini-helium",
            model_name=used_model,
            reply=reply_text,
            is_repair_booking_recommended=True,
            possible_causes=triage.suspected_faults,
        )

    reply = (
        f"1. **Likely issue:** For your {payload.device_category}, symptoms suggest "
        f"{', '.join(triage.suspected_faults[:2])}.\n"
        f"2. **What you can try now:**\n"
        f"- Avoid forced charging if overheating, swelling, or liquid exposure is present.\n"
        f"- Back up critical data if the device still powers on stably.\n"
        f"3. **When to seek repair:** Estimated workshop window is ~{triage.estimated_bench_time_hours} hrs "
        f"(typical range BDT {int(triage.estimated_cost_min)}–{int(triage.estimated_cost_max)}). "
        f"Post a Repair Request on Meramot so verified technicians can submit itemized bids."
    )

    return DiagnosticChatResponse(
        status="success",
        provider="fastapi-heuristic",
        model_name="meramot-hardware-triage-v2",
        reply=reply,
        is_repair_booking_recommended=True,
        possible_causes=triage.suspected_faults,
        quota_exceeded=quota_exceeded,
        quota_message=DEFAULT_QUOTA_MESSAGE if quota_exceeded else None,
        reset_at=reset_meta.get("reset_at") if (quota_exceeded and reset_meta) else None,
        retry_after_seconds=reset_meta.get("retry_after_seconds") if (quota_exceeded and reset_meta) else None,
    )


def _detect_appliance_local(combined: str) -> bool:
    text = combined.lower()
    return any(
        kw in text
        for kw in (
            "refrigerator", "fridge", "washing machine", "air conditioner",
            "microwave", "oven", "freezer", "dishwasher", "water heater", "geyser",
        )
    )


def _detect_rubbish_local(brand: str, model: str) -> bool:
    combined = f"{brand} {model}".strip().lower()
    if not combined:
        return False
    if any(m in combined for m in ("asdfgh", "qwerty", "zxcvbn", "rubbish", "gibberish", "nonsense")):
        return True
    if re.search(r"(.)\1{4,}", combined.replace(" ", "")):
        return True
    shorthand_allow = {
        "mbp", "mba", "xps", "rtx", "gtx", "ssd", "hdd", "lcd", "led",
        "crt", "ups", "tv", "pc", "hp", "lg", "msi", "rog", "ps5", "ps4",
        "s24", "s23", "m1", "m2", "m3", "m4", "tuf", "nvr", "dvr",
    }
    for tok in combined.split():
        alpha = re.sub(r"[^a-z]", "", tok)
        if len(alpha) >= 6 and not re.search(r"\d", tok) and not re.search(r"[aeiouy]", alpha) and tok not in shorthand_allow:
            return True
    return False


@app.post("/api/ai/suggest-model")
def suggest_device_model(payload: SuggestModelRequest):
    """
    Live Google-style Tech-Device Autocomplete & Spec Extractor
    """
    brand = (payload.brand or "").strip()
    model = (payload.model or "").strip()
    device_type_hint = (payload.deviceType or "").strip()
    if not brand and not model:
        return {"ok": False, "suggestions": [], "isAppliance": False, "isRubbish": False}

    if _detect_appliance_local(f"{brand} {model}"):
        return {
            "ok": True,
            "provider": "zero-token-guard",
            "model_name": "local-guard",
            "suggestions": [],
            "isAppliance": True,
            "isRubbish": False,
            "quota_exceeded": False,
        }

    if _detect_rubbish_local(brand, model):
        return {
            "ok": True,
            "provider": "zero-token-guard",
            "model_name": "local-guard",
            "suggestions": [],
            "isAppliance": False,
            "isRubbish": True,
            "quota_exceeded": False,
        }

    max_items = 6 if payload.deeperSearch else 5
    deeper_note = (
        "Prior matches rejected: search deeper for phonetic/swapped typos, missing spaces, older/discontinued & regional variants."
        if payload.deeperSearch
        else "Return live prefix autocomplete completions for real consumer tech devices only."
    )
    type_hint_text = (
        f"\nSelected Category Hint (soft rank boost unless user clearly typed another device): {device_type_hint}"
        if device_type_hint and device_type_hint.lower() != "other"
        else ""
    )

    today_label = datetime.now().strftime("%B %d, %Y")
    system_prompt = (
        f"Today's Date: {today_label}. Act like Google Search autocomplete strictly for consumer ELECTRONIC & TECH devices only (phones, laptops, tablets, PCs, watches, audio, monitors, TVs, cameras, consoles, routers, drones, printers). Never return food, clothing, vehicles, furniture, or non-tech products.\n"
        f"{deeper_note}\n"
        'CRITICAL: Users type partial prefixes in either Brand or Model (e.g. "samsu", "macb", "ip15", "think", "redm", "gala s", "xps"). Treat ANY partial tech prefix or typo as live prefix completion returning 4-'
        f'{max_items} popular matching models! NEVER set "isRubbish": true for a partial brand or model prefix.\n'
        "Brand typos/prefixes: samsu/samsang->Samsung, aple/appl->Apple, huwei->Huawei, xaomi/redm->Xiaomi, lnovo/leno->Lenovo, opop->Oppo, assu->Asus, del->Dell, tosiba->Toshiba, raelme->Realme, onne plus->OnePlus, sont->Sony, noka->Nokia.\n"
        "Shorthand/prefixes: tabe->Tab E, macbok/macb/mbp->MacBook Pro, mba->MacBook Air, ipho/ip15pm->iPhone 15 Pro Max, gala/s24u->Galaxy S24 Ultra, rn13->Redmi Note 13, thinkpd/think/tpad->ThinkPad, surfce->Surface, swch->Switch, airpd->AirPods, rog g14->ROG Zephyrus G14, 840 g8->EliteBook 840 G8.\n"
        'Heavy home appliance (fridge/washer/AC/microwave/oven) => "isAppliance":true. Unmistakable random gibberish only => "isRubbish":true.\n'
        f'Return strict JSON {{"isAppliance":bool,"isRubbish":bool,"suggestions":[up to {max_items} items]}}.\n'
        'Each item: "brand", "model" (FULL commercial variant w/ size, CPU/chip, RAM/storage, panel, "(Year)"), "deviceType" (Laptop, Desktop, Mobile Phone, Tablet, Smartwatch, Fitness Tracker, Headphones/Earbuds, Smart TV, Monitor, Speaker, Printer, Scanner, Camera, Action Camera, Game Console, VR Headset, Router/Modem, Drone, Projector, Power Bank, UPS, E-Reader, External Storage, Keyboard, Streaming Device, Dash Cam, GPS Device, Smart Home Device, or concise Title Case category), "specs" ("[Category] • [Year] • [Key Spec]").'
    )
    user_prompt = f"Brand: {brand}\nModel: {model}{type_hint_text}"

    gem, quota_exceeded, reset_meta = _call_gemini_with_quota(
        system_prompt,
        [{"role": "user", "parts": [{"text": user_prompt}]}],
        expect_json=True,
        temperature=0.55 if payload.deeperSearch else 0.15,
        max_output_tokens=900 if payload.deeperSearch else 650,
    )
    if gem is not None:
        raw_text, used_model = gem
        try:
            parsed = json.loads(_strip_json_fences(raw_text))
            return {
                "ok": True,
                "provider": "gemini-helium",
                "model_name": used_model,
                "suggestions": parsed.get("suggestions") or [],
                "isAppliance": bool(parsed.get("isAppliance")),
                "isRubbish": bool(parsed.get("isRubbish")),
                "quota_exceeded": False,
            }
        except Exception:
            pass

    return {
        "ok": False,
        "suggestions": [],
        "isAppliance": False,
        "isRubbish": False,
        "quota_exceeded": quota_exceeded,
        "quota_message": DEFAULT_QUOTA_MESSAGE if quota_exceeded else None,
        "reset_at": reset_meta.get("reset_at") if (quota_exceeded and reset_meta) else None,
        "retry_after_seconds": reset_meta.get("retry_after_seconds") if (quota_exceeded and reset_meta) else None,
        "quota_reason": reset_meta.get("quota_reason") if (quota_exceeded and reset_meta) else None,
    }


@app.post("/api/ai/classify-issue")
def classify_issue_category(payload: ClassifyIssueRequest):
    """
    Banglish / Bengali / English Auto Issue Category Classifier (from CSE 471 Meramot)
    """
    problem = (payload.problem or "").strip()
    if len(problem) < 5:
        return {"ok": False, "issueCategory": None, "isNew": False}

    system_prompt = (
        "You are an AI assistant for an electronics repair platform in Bangladesh. "
        "The user's description may be in English, Bengali script, or Banglish (e.g. 'screen ta bhengeche', 'charge hoy na', 'garam hoye jay', 'pani poreche', 'awaz ashche na').\n"
        "Classify the problem into the BEST matching category from:\n"
        '"Screen or display", "Battery or charging", "Keyboard or touchpad", "Performance or overheating", '
        '"Water damage", "Speaker or microphone", "Camera issue", "Software or OS", '
        '"Network or connectivity", "Data recovery", "Parts replacement", "Other".\n'
        'If none fit cleanly, create a short 2-4 word Title Case category (e.g. "Hinge or body damage", "Port or connector") and set "isNew": true.\n'
        'Respond ONLY with valid JSON: {"issueCategory": "...", "isNew": false}'
    )

    gem, quota_exceeded, reset_meta = _call_gemini_with_quota(
        system_prompt,
        [{"role": "user", "parts": [{"text": f"Problem description: {problem}"}]}],
        expect_json=True,
        temperature=0.1,
        max_output_tokens=128,
    )
    if gem is not None:
        raw_text, used_model = gem
        try:
            parsed = json.loads(_strip_json_fences(raw_text))
            return {
                "ok": True,
                "provider": "gemini-helium",
                "model_name": used_model,
                "issueCategory": parsed.get("issueCategory"),
                "isNew": bool(parsed.get("isNew")),
                "quota_exceeded": False,
            }
        except Exception:
            pass

    return {
        "ok": False,
        "issueCategory": None,
        "isNew": False,
        "quota_exceeded": quota_exceeded,
        "quota_message": DEFAULT_QUOTA_MESSAGE if quota_exceeded else None,
        "reset_at": reset_meta.get("reset_at") if (quota_exceeded and reset_meta) else None,
        "retry_after_seconds": reset_meta.get("retry_after_seconds") if (quota_exceeded and reset_meta) else None,
        "quota_reason": reset_meta.get("quota_reason") if (quota_exceeded and reset_meta) else None,
    }


@app.post("/api/ai/suggest-vendor-services")
def suggest_vendor_services(payload: SuggestVendorServicesRequest):
    """
    Vendor Shop AI Service Suggestions (from CSE 471 Meramot)
    """
    system_prompt = (
        "You are a business assistant for electronics repair shops in Bangladesh. "
        "Based on the shop's specialties and existing services, suggest 3 to 5 new, relevant repair services they do NOT already offer.\n"
        'Return strict JSON: {"suggestions": [{"suggestedName": "...", "deviceType": "...", "issueCategory": "...", "suggestedDesc": "...", "suggestedPrice": 2500}]}'
    )
    specs_str = ", ".join(payload.specialties) or "General Repair"
    existing_str = ", ".join(payload.existingServiceNames) or "None"
    user_prompt = f"Specialties: {specs_str}\nExisting Services: {existing_str}"

    gem, quota_exceeded, reset_meta = _call_gemini_with_quota(
        system_prompt,
        [{"role": "user", "parts": [{"text": user_prompt}]}],
        expect_json=True,
        temperature=0.7,
        max_output_tokens=800,
    )
    if gem is not None:
        raw_text, used_model = gem
        try:
            parsed = json.loads(_strip_json_fences(raw_text))
            return {
                "ok": True,
                "provider": "gemini-helium",
                "model_name": used_model,
                "suggestions": parsed.get("suggestions") or [],
                "quota_exceeded": False,
            }
        except Exception:
            pass

    return {
        "ok": False,
        "suggestions": [],
        "quota_exceeded": quota_exceeded,
        "quota_message": DEFAULT_QUOTA_MESSAGE if quota_exceeded else None,
        "reset_at": reset_meta.get("reset_at") if (quota_exceeded and reset_meta) else None,
        "retry_after_seconds": reset_meta.get("retry_after_seconds") if (quota_exceeded and reset_meta) else None,
        "quota_reason": reset_meta.get("quota_reason") if (quota_exceeded and reset_meta) else None,
    }


if __name__ == "__main__":
    import uvicorn

    port = int(os.getenv("PORT", "5000"))
    host = os.getenv("HOST", "127.0.0.1")
    uvicorn.run("main:app", host=host, port=port, reload=True)
