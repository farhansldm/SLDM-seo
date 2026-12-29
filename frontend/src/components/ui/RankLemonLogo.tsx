/**
 * RankLemon brand mark and wordmark recreated as crisp inline SVGs.
 * Matches the official RankLemon identity:
 * - Lemon yellow (#FFD90A), Emerald green (#057A4B), Deep navy (#141538).
 */

interface RankLemonMarkProps {
  size?: number;
  variant?: "color" | "mono-dark" | "mono-light";
  className?: string;
}

export function RankLemonMark({ size = 32, variant = "color", className }: RankLemonMarkProps) {
  const isMonoDark = variant === "mono-dark";
  const isMonoLight = variant === "mono-light";
  const lemonFill = isMonoDark ? "#141538" : isMonoLight ? "#FFFFFF" : "#FFD90A";
  const leafFill = isMonoDark ? "#141538" : isMonoLight ? "#FFFFFF" : "#057A4B";
  const barNavy = isMonoDark ? "#FFFFFF" : isMonoLight ? "#141538" : "#141538";
  const barGreen = isMonoDark ? "#FFFFFF" : isMonoLight ? "#141538" : "#057A4B";

  return (
    <svg
      aria-hidden="true"
      className={className}
      fill="none"
      height={size}
      viewBox="0 0 120 112"
      width={size}
      xmlns="http://www.w3.org/2000/svg"
    >
      {/* Emerald green citrus leaf */}
      <path
        d="M80 24 C80 10, 94 4, 110 6 C108 21, 97 30, 80 24 Z"
        fill={leafFill}
      />
      {/* Tilted lemon body with pointed citrus tips */}
      <g transform="rotate(-18 56 60)">
        <path
          d="M11 60 C11 55, 16 52, 20 50 C25 32, 41 25, 58 25 C75 25, 90 32, 95 50 C99 52, 104 55, 104 60 C104 65, 99 68, 95 70 C90 88, 75 95, 58 95 C41 95, 25 88, 20 70 C16 68, 11 65, 11 60 Z"
          fill={lemonFill}
        />
      </g>
      {/* 3 rising SEO ranking bars */}
      <rect fill={barNavy} height="22" rx="3.5" width="12" x="35" y="58" />
      <rect fill={barNavy} height="33" rx="3.5" width="12" x="51" y="47" />
      <rect fill={barGreen} height="46" rx="3.5" width="12" x="67" y="34" />
    </svg>
  );
}

interface RankLemonLogoProps {
  tone?: "light" | "dark";
  compact?: boolean;
  size?: number;
  subtitle?: string;
}

export function RankLemonLogo({ tone = "light", compact = false, size = 34, subtitle }: RankLemonLogoProps) {
  const isDark = tone === "dark";
  const rankWordColor = isDark ? "#FFFFFF" : "#141538";
  const lemonWordColor = isDark ? "#FFD90A" : "#057A4B";
  const subtitleColor = isDark ? "rgba(255,255,255,0.72)" : undefined;

  return (
    <span
      className="ranklemon-logo"
      style={{
        display: "inline-flex",
        alignItems: "center",
        gap: compact ? 0 : 9,
        minWidth: 0,
      }}
    >
      <RankLemonMark size={size} variant="color" />
      {!compact ? (
        <span style={{ display: "grid", lineHeight: 1.08, minWidth: 0 }}>
          <strong
            style={{
              fontSize: Math.round(size * 0.56),
              fontWeight: 800,
              letterSpacing: "-0.03em",
              whiteSpace: "nowrap",
            }}
          >
            <span style={{ color: rankWordColor }}>Rank</span>
            <span style={{ color: lemonWordColor }}>Lemon</span>
          </strong>
          {subtitle ? (
            <small
              style={{
                fontSize: "0.72rem",
                fontWeight: 500,
                color: subtitleColor,
                marginTop: 2,
              }}
            >
              {subtitle}
            </small>
          ) : null}
        </span>
      ) : null}
    </span>
  );
}
