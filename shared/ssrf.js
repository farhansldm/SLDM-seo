function cleanIp(address) {
  return String(address ?? "")
    .trim()
    .toLowerCase()
    .replace(/^\[|\]$/g, "")
    .split("%")[0];
}

function isPrivateIpv4Parts(a, b) {
  if ([a, b].some((part) => !Number.isInteger(part) || part < 0 || part > 255)) return true;
  if (a === 0 || a === 10 || a === 127) return true;
  if (a === 169 && b === 254) return true;
  if (a === 172 && b >= 16 && b <= 31) return true;
  if (a === 192 && b === 168) return true;
  if (a === 100 && b >= 64 && b <= 127) return true; // Carrier-grade NAT (RFC 6598)
  if (a === 192 && b === 0) return true; // IETF protocol / TEST-NET-1
  if (a === 198 && (b === 18 || b === 19)) return true; // Benchmarking
  if (a >= 224) return true; // Multicast & reserved
  return false;
}

function parseIpv4(address) {
  const parts = address.split(".");
  if (parts.length !== 4 || parts.some((part) => !/^\d{1,3}$/.test(part))) return null;
  const numbers = parts.map(Number);
  if (numbers.some((num) => num > 255)) return null;
  return numbers;
}

export function isPrivateIp(address) {
  const ip = cleanIp(address);
  if (!ip) return true;

  const ipv4 = parseIpv4(ip);
  if (ipv4) return isPrivateIpv4Parts(ipv4[0], ipv4[1]);

  if (ip === "::" || ip === "::1" || ip === "0:0:0:0:0:0:0:1" || ip === "0:0:0:0:0:0:0:0") return true;

  // Handle IPv4-mapped IPv6 in dotted form (e.g. ::ffff:127.0.0.1 or 0:0:0:0:0:ffff:127.0.0.1)
  const mappedDotted = ip.match(/^(?:::ffff:|0:0:0:0:0:ffff:|::)(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})$/i);
  if (mappedDotted) {
    const mapped = parseIpv4(mappedDotted[1]);
    return !mapped || isPrivateIpv4Parts(mapped[0], mapped[1]);
  }

  // Handle IPv4-mapped IPv6 in hex form (e.g. ::ffff:7f00:1 or ::ffff:7f00:0001)
  const mappedHex = ip.match(/^(?:::ffff:|0:0:0:0:0:ffff:)([0-9a-f]{1,4}):([0-9a-f]{1,4})$/i);
  if (mappedHex) {
    const hi = Number.parseInt(mappedHex[1], 16);
    const lo = Number.parseInt(mappedHex[2], 16);
    return isPrivateIpv4Parts((hi >> 8) & 0xff, hi & 0xff) || Number.isNaN(lo);
  }

  // Unique local (fc00::/7), link-local (fe80::/10), multicast (ff00::/8)
  if (/^(?:fc|fd|fe8|fe9|fea|feb|ff)/i.test(ip)) return true;

  return false;
}

function isOpaqueNumericHostname(hostname) {
  // Block single-integer (2130706433), hex (0x7f000001), or octal-dot IPv4 encodings
  if (/^(?:\d+|0x[0-9a-f]+)$/i.test(hostname)) return true;
  if (/^0\d+\./.test(hostname) || /\.0\d+/.test(hostname)) return true;
  return false;
}

export function validatePublicHostname(url) {
  if (!["http:", "https:"].includes(url.protocol)) {
    throw new Error("Only HTTP and HTTPS websites can be audited");
  }
  if (url.username || url.password) {
    throw new Error("Website URLs cannot contain credentials");
  }
  const hostname = cleanIp(url.hostname);
  if (
    !hostname ||
    hostname === "localhost" ||
    hostname.endsWith(".localhost") ||
    hostname.endsWith(".local") ||
    hostname.endsWith(".internal") ||
    hostname.endsWith(".arpa") ||
    isOpaqueNumericHostname(hostname)
  ) {
    throw new Error("Private network websites cannot be audited");
  }
  if (hostname.includes(":") || parseIpv4(hostname)) {
    if (isPrivateIp(hostname)) throw new Error("Private network websites cannot be audited");
  }
  return hostname;
}

export async function assertPublicTarget(url, resolveAddresses) {
  const hostname = validatePublicHostname(url);
  if (hostname.includes(":") || parseIpv4(hostname)) {
    if (isPrivateIp(hostname)) throw new Error("Private network websites cannot be audited");
    return;
  }
  if (typeof resolveAddresses === "function") {
    const addresses = await resolveAddresses(hostname);
    if (!addresses?.length || addresses.some((entry) => isPrivateIp(typeof entry === "string" ? entry : entry?.address))) {
      throw new Error("Private network websites cannot be audited");
    }
  }
}
