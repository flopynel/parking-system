import { useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import sample from "@/assets/capture-sample.jpg";
import { loadDemoMode, loadDemoState, saveDemoMode, saveDemoState } from "@/services/demo-storage";
import {
  adaptParkingStatus,
  api,
  loadConfig,
  normalizePlate,
  samePlate,
  saveConfig,
  type ApiConfig,
  type CaptureEvent,
  type ParkingStatus,
  type Session,
  type WhitelistEntry,
} from "@/services/api";

const VISITOR_PLATES = ["CJ 07 ABC", "IS 44 MKT", "TM 12 DEV", "SB 88 ION", "AG 03 RAZ"];
const UNKNOWN_PLATES = ["BV 99 BAD", "XX 00 NOK", "GL 66 HAX"];

function seed(): ParkingStatus {
  const now = Date.now();
  const min = 60_000;
  const s = (id: string, plate: string, accessType: Session["accessType"], entryAgo: number, exitAgo: number | null, spot: number | null, status: Session["status"]): Session => ({
    id, plate, accessType, entryAt: now - entryAgo * min, exitAt: exitAgo === null ? null : now - exitAgo * min, status, spot, photo: sample, confidence: 92 + Math.random() * 7,
  });
  return {
    capacity: 5,
    barrierOpen: false,
    sensorEntry: false,
    sensorExit: false,
    whitelist: [
      { plate: "CV 10 PRO", owner: "Florin Soare", phone: "+40 722 000 111" },
      { plate: "BV 25 XYZ", owner: "Andreea Pop", phone: "+40 733 222 333" },
      { plate: "B 100 TEST", owner: "Laborator IoT", phone: "+40 744 444 555" },
    ],
    sessions: [
      s("s1", "CV 10 PRO", "whitelist", 14, null, 1, "parked"),
      s("s2", "CJ 07 ABC", "visitor", 47, null, 3, "parked"),
      s("s3", "B 100 TEST", "whitelist", 6, null, 4, "parked"),
      s("s4", "BV 99 BAD", "rejected", 90, null, null, "blocked"),
      s("s5", "BV 25 XYZ", "whitelist", 180, 120, null, "exited"),
    ],
    lastEvent: { kind: "entry", plate: "B 100 TEST", at: now - 6 * min, confidence: 98.4, photo: sample },
  };
}

export function useParking() {
  const [config, setConfigState] = useState<ApiConfig>({ baseUrl: "", apiKey: "", capacity: 5 });
  const [demo, setDemo] = useState(true);
  const [online, setOnline] = useState(false);
  const [state, setState] = useState<ParkingStatus>(seed);
  const [liveState, setLiveState] = useState<ParkingStatus>({ capacity: 5, barrierOpen: false, sensorEntry: false, sensorExit: false, sessions: [], whitelist: [], lastEvent: null });
  const [mounted, setMounted] = useState(false);
  const [now, setNow] = useState(Date.now());
  const barrierTimer = useRef<ReturnType<typeof setTimeout>>(undefined);
  // Re-fetches live status right after a dashboard action instead of waiting for the next poll.
  const refreshLive = useRef<() => void>(() => {});

  useEffect(() => {
    setMounted(true);
    const c = loadConfig();
    setNow(Date.now());
    setConfigState(c);
    setState((s) => ({ ...(loadDemoState() ?? s), capacity: c.capacity }));
    setDemo(loadDemoMode(!c.baseUrl));
  }, []);

  useEffect(() => {
    if (!mounted) return;
    try { saveDemoState(state); } catch { toast.error("Datele demo nu pot fi salvate — spațiu insuficient sau stocare blocată. Reduceți dimensiunea pozei test."); }
  }, [mounted, state]);

  useEffect(() => {
    if (!mounted) return;
    try { saveDemoMode(demo); } catch { toast.error("Modul selectat nu poate fi salvat"); }
  }, [mounted, demo]);

  useEffect(() => () => clearTimeout(barrierTimer.current), []);

  useEffect(() => {
    const t = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(t);
  }, []);

  // Poll real backend every 1s when not in demo mode (skips a tick if the previous request is still running)
  useEffect(() => {
    if (!mounted || demo) { setOnline(false); return; }
    let alive = true;
    let inFlight = false;
    const poll = async () => {
      if (inFlight) return;
      inFlight = true;
      try {
        const data = await api.getStatus(config);
        if (alive) { setLiveState(adaptParkingStatus(data, config)); setOnline(data.esp32Online); }
      } catch {
        if (alive) setOnline(false);
      } finally {
        inFlight = false;
      }
    };
    poll();
    refreshLive.current = () => { void poll(); };
    const t = setInterval(poll, 1000);
    return () => { alive = false; clearInterval(t); refreshLive.current = () => {}; };
  }, [mounted, demo, config]);

  const pulseBarrier = useCallback((sensor: "sensorEntry" | "sensorExit") => {
    setState((s) => ({ ...s, barrierOpen: true, [sensor]: true }));
    clearTimeout(barrierTimer.current);
    barrierTimer.current = setTimeout(() => {
      setState((s) => ({ ...s, barrierOpen: false, sensorEntry: false, sensorExit: false }));
    }, 4000);
  }, []);

  // Runs a backend mutation in live mode: shows the server's error message and refreshes on success.
  const live = async (action: () => Promise<unknown>, success?: string) => {
    try {
      await action();
      if (success) toast.success(success);
      refreshLive.current();
      return true;
    } catch (e) {
      toast.error(e instanceof Error && e.message ? e.message : "Backend indisponibil");
      return false;
    }
  };

  const setConfig = (c: ApiConfig, whitelistOnly?: boolean) => {
    try { saveConfig(c); } catch { toast.error("Configurarea nu poate fi salvată"); return; }
    setConfigState(c);
    if (demo) {
      setState((s) => ({ ...s, capacity: c.capacity, ...(whitelistOnly === undefined ? {} : { whitelistOnly }) }));
      toast.success("Configurare salvată");
      return;
    }
    // Live mode: capacity and access policy live in the backend (gestionare.json).
    void live(() => api.updateSettings(c, { maxCapacity: c.capacity, ...(whitelistOnly === undefined ? {} : { whitelistOnly }) }), "Configurare salvată");
  };

  const simulateEntry = (plateIn?: string, photo: string = sample) => {
    if (!demo) return;
    const wl0 = state.whitelist.map((w) => w.plate);
    const pick = plateIn || (Math.random() < 0.5 && wl0.length ? wl0[Math.floor(Math.random() * wl0.length)] : VISITOR_PLATES[Math.floor(Math.random() * VISITOR_PLATES.length)]);
    const id = crypto.randomUUID();
    setState((s) => {
      const parked = s.sessions.filter((x) => x.status === "parked");
      const wl = s.whitelist.map((w) => w.plate);
      const plate = normalizePlate(pick ?? "");
      const confidence = 90 + Math.random() * 9.5;
      if (parked.some((p) => p.plate === plate)) {
        toast.warning(`${plate} este deja în parcare`);
        return s;
      }
      const taken = new Set(parked.map((p) => p.spot));
      // No per-spot sensors: assign a random free spot (same rule as the backend).
      const free = Array.from({ length: s.capacity }, (_, i) => i + 1).filter((n) => !taken.has(n));
      const spot = free[Math.floor(Math.random() * free.length)];
      if (!spot) {
        toast.error("Parcare plină — acces respins");
        const ev: CaptureEvent = { kind: "rejected", plate, at: Date.now(), confidence, photo };
        return { ...s, lastEvent: ev, sessions: [{ id: crypto.randomUUID(), plate, accessType: "rejected", entryAt: Date.now(), exitAt: null, status: "blocked", spot: null, photo, confidence, note: "Parcare plină" }, ...s.sessions] };
      }
      const authorized = wl.some((w) => samePlate(w, plate));
      if (s.whitelistOnly && !authorized) {
        toast.error(`Acces respins: ${plate} nu este autorizat`);
        const ev: CaptureEvent = { kind: "rejected", plate, at: Date.now(), confidence, photo };
        return { ...s, lastEvent: ev, sessions: [{ id: crypto.randomUUID(), plate, accessType: "rejected", entryAt: Date.now(), exitAt: null, status: "blocked", spot: null, photo, confidence, note: "Număr neautorizat" }, ...s.sessions] };
      }
      const accessType = authorized ? "whitelist" : "visitor";
      toast.success(`Intrare detectată: ${plate} → Locul ${spot}`);
      pulseBarrier("sensorEntry");
      return {
        ...s,
        lastEvent: { kind: "entry", plate, at: Date.now(), confidence, photo },
        sessions: [{ id, plate, accessType, entryAt: Date.now(), exitAt: null, status: "parked", spot, photo, confidence }, ...s.sessions],
      };
    });
  };

  const simulateExit = () => {
    if (!demo) return;
    const parked = state.sessions.filter((x) => x.status === "parked");
    if (!parked.length) { toast.info("Nicio mașină în parcare"); return; }
    const target = parked[Math.floor(Math.random() * parked.length)];
    if (!target) return;
    toast.success(`Ieșire confirmată: ${target.plate}`);
    pulseBarrier("sensorExit");
    setState((s) => {
      return {
        ...s,
        lastEvent: { kind: "exit", plate: target.plate, at: Date.now(), confidence: 93 + Math.random() * 6, photo: target.photo },
        sessions: s.sessions.map((x) => (x.id === target.id ? { ...x, status: "exited", exitAt: Date.now(), spot: null, exitPhoto: target.photo } : x)),
      };
    });
  };

  const simulateUnknown = () => {
    if (!demo) return;
    const plate = UNKNOWN_PLATES[Math.floor(Math.random() * UNKNOWN_PLATES.length)];
    if (!plate) return;
    const confidence = 85 + Math.random() * 10;
    toast.error(`Acces respins: ${plate}`);
    setState((s) => ({
      ...s,
      lastEvent: { kind: "rejected", plate, at: Date.now(), confidence, photo: sample },
      sessions: [{ id: crypto.randomUUID(), plate, accessType: "rejected", entryAt: Date.now(), exitAt: null, status: "blocked", spot: null, photo: sample, confidence, note: "Număr neautorizat" }, ...s.sessions],
    }));
  };

  const toggleBarrier = async () => {
    if (!demo) {
      await live(() => api.toggleBarrier(config), "Comandă trimisă barierei");
      return;
    }
    setState((s) => ({ ...s, barrierOpen: !s.barrierOpen }));
    toast.info("Barieră acționată manual");
  };

  const closeSession = async (id: string) => {
    if (!demo) { await live(() => api.closeSession(config, id), "Sesiune închisă manual"); return; }
    setState((s) => ({ ...s, sessions: s.sessions.map((x) => (x.id === id ? { ...x, status: "exited", exitAt: Date.now(), spot: null } : x)) }));
    toast.success("Sesiune închisă manual");
  };

  const notifySms = async (id: string) => {
    if (!demo) { await live(() => api.notifySms(config, id), "Notificare SMS trimisă"); return; }
    toast.success("Notificare SMS trimisă (simulare)");
  };

  const addWhitelist = async (e: WhitelistEntry) => {
    const entry = { ...e, plate: normalizePlate(e.plate) };
    if ((demo ? state : liveState).whitelist.some((w) => samePlate(w.plate, entry.plate))) { toast.warning("Numărul există deja"); return; }
    if (!demo) { await live(() => api.addWhitelist(config, entry), `${entry.plate} adăugat în whitelist`); return; }
    setState((s) => ({ ...s, whitelist: [...s.whitelist, entry] }));
    toast.success(`${entry.plate} adăugat în whitelist`);
  };

  const removeWhitelist = async (plate: string) => {
    if (!demo) { if (await live(() => api.removeWhitelist(config, plate))) toast.info(`${plate} eliminat`); return; }
    setState((s) => ({ ...s, whitelist: s.whitelist.filter((w) => w.plate !== plate) }));
    toast.info(`${plate} eliminat`);
  };

  const resetDemo = () => {
    clearTimeout(barrierTimer.current);
    const fresh = { ...seed(), capacity: config.capacity };
    try { saveDemoState(fresh); } catch { toast.error("Datele demo nu pot fi salvate"); return; }
    setState(fresh);
    toast.success("Datele demo au fost resetate");
  };

  return {
    mounted, state: demo ? state : liveState, now, demo, setDemo, online, config, setConfig, resetDemo,
    simulateEntry, simulateExit, simulateUnknown, toggleBarrier, closeSession, notifySms, addWhitelist, removeWhitelist,
  };
}
