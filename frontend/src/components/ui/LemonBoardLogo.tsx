/**
 * LemonBoard brand mark and wordmark recreated as crisp inline SVGs.
 * Matches the official LemonBoard identity:
 * - Lemon yellow (#FFD41D), Royal blue (#2847D8), Deep navy (#141538).
 */

interface LemonMarkProps {
  size?: number;
  variant?: "color" | "mono-dark" | "mono-light";
  className?: string;
}

export function LemonMark({ size = 32, variant = "color", className }: LemonMarkProps) {
  const isMonoDark = variant === "mono-dark";
  const isMonoLight = variant === "mono-light";
  const lemonFill = isMonoDark ? "#141538" : isMonoLight ? "#FFFFFF" : "#FFD41D";
  const leafFill = isMonoDark ? "#141538" : isMonoLight ? "#FFFFFF" : "#2847D8";
  const tileDark = isMonoDark ? "#FFFFFF" : isMonoLight ? "#141538" : "#141538";
  const tileAccent = isMonoDark ? "#FFFFFF" : isMonoLight ? "#141538" : "#2847D8";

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
      {/* Royal blue citrus leaf */}
      <path
        d="M78 24 C78 10, 92 4, 108 6 C106 20, 95 29, 78 24 Z"
        fill={leafFill}
      />
      {/* Tilted lemon body with citrus tips */}
      <g transform="rotate(-18 56 60)">
        <path
          d="M11 60 C11 55, 16 52, 20 50 C25 32, 41 25, 58 25 C75 25, 90 32, 95 50 C99 52, 104 55, 104 60 C104 65, 99 68, 95 70 C90 88, 75 95, 58 95 C41 95, 25 88, 20 70 C16 68, 11 65, 11 60 Z"
          fill={lemonFill}
        />
      </g>
      {/* 3-column dashboard tile grid */}
      <rect fill={tileDark} height="15" rx="3.5" width="13" x="34" y="42" />
      <rect fill={tileDark} height="19" rx="3.5" width="13" x="34" y="60" />
      <rect fill={tileDark} height="27" rx="3.5" width="13" x="50" y="39" />
      <rect fill={tileDark} height="13" rx="3.5" width="13" x="50" y="69" />
      <rect fill={tileDark} height="12" rx="3.5" width="13" x="66" y="42" />
      <rect fill={tileAccent} height="18" rx="3.5" width="13" x="66" y="57" />
    </svg>
  );
}

interface LemonBoardLogoProps {
  tone?: "light" | "dark";
  compact?: boolean;
  size?: number;
  subtitle?: string;
}

export function LemonBoardLogo({ tone = "light", compact = false, size = 34, subtitle }: LemonBoardLogoProps) {
  const isDark = tone === "dark";
  const lemonWordColor = isDark ? "#FFFFFF" : "#2847D8";
  const boardWordColor = isDark ? "#FFD41D" : "#141538";
  const subtitleColor = isDark ? "rgba(255,255,255,0.72)" : undefined;

  return (
    <span
      className="lemonboard-logo"
      style={{
        display: "inline-flex",
        alignItems: "center",
        gap: compact ? 0 : 9,
        minWidth: 0,
      }}
    >
      <LemonMark size={size} variant="color" />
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
            <span style={{ color: lemonWordColor }}>Lemon</span>
            <span style={{ color: boardWordColor }}>Board</span>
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
