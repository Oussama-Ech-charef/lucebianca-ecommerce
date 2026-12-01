"use client";

import Image from "next/image";
import Link from "next/link";
import { motion, useReducedMotion, useScroll, useTransform } from "framer-motion";
import { useRef, useState, useSyncExternalStore } from "react";

const emptySubscribe = () => () => {};

// Optional hero background video. Defaults to /hero.mp4 in frontend/public/
// (with automatic fallback to the CSS/logo media layer on error or reduced motion).
const HERO_VIDEO_URL = (process.env.NEXT_PUBLIC_HERO_VIDEO_URL ?? "/hero.mp4").trim();
const HERO_VIDEO_POSTER = (process.env.NEXT_PUBLIC_HERO_VIDEO_POSTER ?? "").trim();

/**
 * Hero — spec 3.6. Background media layers inside <HeroMedia />: dark base,
 * hairlines, the logo watermark (slow CSS drift), and a soft light sweep.
 * The ambient motion is CSS-only — keyframes live in app/globals.css
 * (@theme animations) and stop for prefers-reduced-motion users via
 * motion-reduce utilities. Parallax and foreground are unchanged.
 */
export default function Hero() {
  const sectionRef = useRef<HTMLElement>(null);
  const prefersReducedMotion = useReducedMotion();
  const { scrollYProgress } = useScroll({
    target: sectionRef,
    offset: ["start start", "end start"],
  });

  // Background drifts slower than the foreground text (light parallax).
  const backgroundY = useTransform(
    scrollYProgress,
    [0, 1],
    prefersReducedMotion ? [0, 0] : [0, 140],
  );
  const contentY = useTransform(
    scrollYProgress,
    [0, 1],
    prefersReducedMotion ? [0, 0] : [0, -80],
  );
  const contentOpacity = useTransform(
    scrollYProgress,
    [0, 0.6],
    prefersReducedMotion ? [1, 1] : [1, 0],
  );

  return (
    <section
      ref={sectionRef}
      className="relative flex min-h-[90vh] items-center overflow-hidden bg-neutral-950 text-white"
    >
      <motion.div style={{ y: backgroundY }} className="absolute inset-0">
        <HeroMedia />
      </motion.div>

      <motion.div
        style={{ y: contentY, opacity: contentOpacity }}
        className="relative z-10 mx-auto w-full max-w-6xl px-4 py-24 sm:px-6 lg:px-8"
      >
        <p className="font-serif text-lg font-medium text-white/70 tracking-wide mb-4">
          Luce Bianca
        </p>
        <p className="bg-gradient-to-r from-white via-chrome-200 to-chrome-400 bg-clip-text text-xs uppercase tracking-[0.4em] text-transparent">
          Premium custom t-shirts · Casablanca
        </p>
        <h1 className="mt-6 max-w-3xl font-serif text-5xl leading-[1.05] tracking-tight sm:text-6xl lg:text-7xl">
          Casual luxury,
          <br />
          <span className="bg-gradient-to-br from-white via-chrome-200 to-chrome-500 bg-clip-text italic text-transparent">
            made to be worn in.
          </span>
        </h1>
        <p className="mt-6 max-w-xl text-base text-neutral-300 sm:text-lg">
          Classic fits, original artwork and fabrics you can feel the moment
          you put them on.
        </p>
        <div className="mt-10 flex flex-wrap items-center gap-4">
          <Link
            href="/shop"
            className="rounded-[2px] bg-white px-8 py-3.5 text-sm font-medium tracking-wide text-neutral-950 transition-colors hover:bg-gradient-to-b hover:from-chrome-200 hover:to-chrome-600 hover:text-white"
          >
            Shop now
          </Link>
        </div>
      </motion.div>

      <div
        aria-hidden="true"
        className="absolute bottom-0 left-1/2 z-10 hidden -translate-x-1/2 items-center flex-col pb-8 md:flex"
      >
        <span className="h-12 w-px bg-chrome-600" />
        <span className="mt-3 text-[10px] uppercase tracking-[0.35em] text-chrome-400">
          Scroll
        </span>
      </div>
    </section>
  );
}

function HeroMedia() {
  const prefersReducedMotion = useReducedMotion();
  const isHydrated = useSyncExternalStore(
    emptySubscribe,
    () => true,
    () => false,
  );
  const [videoFailed, setVideoFailed] = useState(false);
  const reducedMotion = isHydrated && prefersReducedMotion === true;
  const showVideo =
    HERO_VIDEO_URL !== "" && !videoFailed && !reducedMotion;
  const showPoster = !showVideo && HERO_VIDEO_POSTER !== "";

  return (
    <div className="absolute inset-0">
      <div className="absolute inset-0 bg-neutral-950" />

      {showVideo ? (
        <video
          className="absolute inset-0 h-full w-full object-cover"
          src={HERO_VIDEO_URL}
          poster={HERO_VIDEO_POSTER !== "" ? HERO_VIDEO_POSTER : undefined}
          autoPlay
          muted
          loop
          playsInline
          preload="metadata"
          aria-hidden="true"
          tabIndex={-1}
          disablePictureInPicture
          onError={() => setVideoFailed(true)}
        />
      ) : showPoster ? (
        <div
          aria-hidden="true"
          className="absolute inset-0 bg-cover bg-center"
          style={{ backgroundImage: `url("${HERO_VIDEO_POSTER}")` }}
        />
      ) : null}

      {showVideo || showPoster ? (
        <div
          aria-hidden="true"
          className="absolute inset-0 bg-gradient-to-r from-neutral-950/45 via-neutral-950/15 to-transparent"
        />
      ) : null}

      {!showVideo && (
        <>
          <span className="absolute left-6 top-14 hidden h-28 w-px bg-white/15 sm:block" />
          <span className="absolute right-6 top-14 hidden h-28 w-px bg-white/15 sm:block" />
          <span className="absolute bottom-16 left-6 hidden w-28 h-px bg-white/15 sm:block" />
          <Image
            src="/logo.png"
            alt=""
            aria-hidden="true"
            width={768}
            height={512}
            sizes="(min-width: 640px) 48rem, 20rem"
            loading="lazy"
            className="pointer-events-none absolute -bottom-24 -right-20 h-80 w-[26rem] select-none object-cover opacity-15 motion-reduce:animate-none animate-watermark-drift sm:-bottom-48 sm:-right-24 sm:h-[48rem] sm:w-[72rem]"
          />
          {/* Ambient light — an oversized, barely-there white radial drifting
              across the hero (CSS keyframes in globals.css). Oversized so its
              edges stay clipped while it moves; static under reduced motion. */}
          <div
            aria-hidden="true"
            className="hero-light-sweep pointer-events-none absolute -inset-[35%] transform-gpu animate-light-sweep motion-reduce:animate-none"
          />
        </>
      )}
    </div>
  );
}