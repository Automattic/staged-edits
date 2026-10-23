      // Shared runtime for generated scenes (scripts/scenes.mjs). Positions are
      // resolved at generation; times resolve here, from window.WT.
      const S = window.WT.scenes[CFG.scene];
      const L = window.WT.lines[CFG.line];
      const P = CFG.prefix;
      const W = 1224, H = 765, S0 = W / 1440;
      const T = (e) => {
        if (typeof e === "number") return e;
        const m = /^(cue:([a-z0-9']+)|line|end|start)\s*(([+-])\s*([0-9.]+))?$/i.exec(String(e).trim());
        if (!m) throw new Error(CFG.scene + ": bad time " + e);
        let base = 0;
        if (m[2]) {
          if (!(m[2] in L.cues)) throw new Error(CFG.scene + ": no cue " + m[2]);
          base = L.cues[m[2]];
        } else if (m[1] === "line") base = L.start;
        else if (m[1] === "end") base = S.duration;
        const off = m[3] ? Number(m[5]) * (m[4] === "-" ? -1 : 1) : 0;
        return base + off;
      };
      const cam = (z, fx, fy) => {
        const s = S0 * z;
        const x = Math.min(0, Math.max(W - 1440 * s, W / 2 - fx * s));
        const y = Math.min(0, Math.max(H - 900 * s, H / 2 - fy * s));
        return { scale: s, x, y };
      };
      const id = (s) => "#" + s;
      const stageEl = (st) => id(P + "-" + st);
      const camEl = (st) => id(P + "-" + st + "-cam");
      const cursorEl = (st) => id(P + "-" + st + "-cursor");

      const tl = gsap.timeline({ paused: true });
      for (const st of CFG.stages) {
        const c = CFG.cam0[st];
        gsap.set(camEl(st), { transformOrigin: "0 0", ...cam(c.z, c.fx, c.fy) });
      }
      const shown = { ...CFG.initial };
      let visible = CFG.firstStage;
      const cursorSeen = {};
      const show = (st, el, t) => {
        if (shown[st] === el) return;
        tl.set(id(shown[st]), { opacity: 0 }, t);
        tl.set(id(el), { opacity: 1 }, t);
        shown[st] = el;
      };

      tl.fromTo(stageEl(CFG.firstStage), { opacity: 0, filter: "blur(8px)" }, { opacity: 1, filter: "blur(0px)", duration: 0.25, ease: "power2.out" }, 0);
      tl.fromTo(id(P + "-kicker"), { opacity: 0 }, { opacity: 1, duration: 0.3 }, 0.1);

      const beats = CFG.beats.map((b) => ({ ...b, t: T(b.at) })).sort((a, b) => a.t - b.t);
      for (const b of beats) {
        if (b.show && b.show !== visible) {
          tl.to(stageEl(visible), { opacity: 0, filter: "blur(8px)", duration: 0.15, ease: "power2.in" }, b.t);
          tl.fromTo(stageEl(b.show), { opacity: 0, filter: "blur(8px)" }, { opacity: 1, filter: "blur(0px)", duration: 0.18, ease: "power2.out", immediateRender: false }, b.t + 0.08);
          visible = b.show;
        }
        if (b.frame) show(b.stage, b.frame, b.t);
        if (b.step) {
          const t1 = T(b.until);
          const n = b.step.length;
          b.step.forEach((el, i) => show(b.stage, el, b.t + ((t1 - b.t) * i) / Math.max(1, n - 1)));
        }
        if (b.cam) {
          tl.to(camEl(b.stage), { ...cam(b.cam.z, b.cam.fx, b.cam.fy), duration: b.cam.dur ?? 0.7, ease: b.cam.ease ?? "power2.inOut" }, b.t);
        }
        if (b.callout) {
          tl.fromTo(id(b.callout), { opacity: 0 }, { opacity: 1, duration: 0.2, immediateRender: false }, b.t);
          if (b.until) tl.to(id(b.callout), { opacity: 0, duration: 0.15 }, T(b.until));
        }
        if (b.chip != null) {
          const el = id(P + "-" + b.stage + "-chip" + b.chip);
          tl.fromTo(el, { opacity: 0, scale: 0.92 }, { opacity: 1, scale: 1, duration: 0.3, ease: "back.out(1.4)", immediateRender: false }, b.t);
          if (b.until) tl.to(el, { opacity: 0, duration: 0.15 }, T(b.until));
        }
        if (b.cursor) {
          const el = cursorEl(b.stage);
          const first = !cursorSeen[b.stage];
          cursorSeen[b.stage] = true;
          tl.fromTo(el, { opacity: 0, x: b.cursor.fx, y: b.cursor.fy, scale: 1 }, { opacity: 1, duration: 0.15, immediateRender: first }, b.t);
          tl.to(el, { x: b.cursor.tx, y: b.cursor.ty, duration: b.cursor.dur ?? 0.5, ease: "power3.inOut" }, b.t + 0.1);
        }
        if (b.click) {
          tl.fromTo(cursorEl(b.stage), { scale: 1 }, { scale: 0.85, duration: 0.08, yoyo: true, repeat: 1, transformOrigin: "2px 2px", immediateRender: false }, b.t);
        }
        if (b.hideCursor) tl.to(cursorEl(b.stage), { opacity: 0, duration: 0.15 }, b.t);
        if (b.head != null) {
          tl.fromTo(id(P + "-h" + b.head) + " .w", { opacity: 0, filter: "blur(6px)" }, { opacity: 1, filter: "blur(0px)", duration: 0.14, stagger: 0.07, ease: "power2.out", immediateRender: false }, b.t);
        }
      }
      if (CFG.exit) {
        tl.to([id(P + "-col"), ...CFG.stages.map(stageEl)], { opacity: 0, duration: 0.25, ease: "power3.in" }, S.duration - 0.3);
      }
      window.__timelines[CFG.scene] = tl;
