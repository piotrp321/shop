import { describe, expect, it } from "vitest";
import { readAuthConfig } from "./config";

const env = {
  STORE_URL: "http://localhost:3000/",
  API_INTERNAL_URL: "http://api",
  REDIS_URL: "redis://redis:6379",
  REDIS_STORE_PASSWORD: "redis-password-value",
  KEYCLOAK_PUBLIC_URL: "http://localhost:8080/",
  KEYCLOAK_INTERNAL_URL: "http://keycloak:8080",
  STORE_CLIENT_SECRET: "client-secret-value",
  STORE_SESSION_SECRET: "s".repeat(64),
};

describe("readAuthConfig", () => {
  it("reads the configuration and drops trailing slashes", () => {
    expect(readAuthConfig(env)).toEqual({
      storeUrl: "http://localhost:3000",
      apiInternalUrl: "http://api",
      redisUrl: "redis://redis:6379",
      redisPassword: "redis-password-value",
      keycloakPublicUrl: "http://localhost:8080",
      keycloakInternalUrl: "http://keycloak:8080",
      clientSecret: "client-secret-value",
      sessionSecret: "s".repeat(64),
      loginRateLimit: 30,
    });
  });

  it("reads the limit of the login starts from STORE_LOGIN_RATE_LIMIT", () => {
    expect(readAuthConfig({ ...env, STORE_LOGIN_RATE_LIMIT: "100000" }).loginRateLimit).toBe(100000);
  });

  it.each(["0", "-5", "1.5", "abc", "10 000", "1e3", " "])("rejects the login limit %j and names the variable", (value) => {
    expect(() => readAuthConfig({ ...env, STORE_LOGIN_RATE_LIMIT: value })).toThrow(
      "STORE_LOGIN_RATE_LIMIT must be a positive integer.",
    );
  });

  it("uses the default limit for an empty STORE_LOGIN_RATE_LIMIT", () => {
    expect(readAuthConfig({ ...env, STORE_LOGIN_RATE_LIMIT: "" }).loginRateLimit).toBe(30);
  });

  it("names every missing variable without printing any value", () => {
    const incomplete = { ...env, STORE_URL: "", REDIS_URL: undefined, REDIS_STORE_PASSWORD: "", STORE_CLIENT_SECRET: undefined };
    let message = "";
    try {
      readAuthConfig(incomplete);
    } catch (error) {
      message = (error as Error).message;
    }
    expect(message).toBe("Missing environment variables: STORE_URL, REDIS_URL, REDIS_STORE_PASSWORD, STORE_CLIENT_SECRET.");
  });

  it("rejects a short session secret without printing it", () => {
    let message = "";
    try {
      readAuthConfig({ ...env, STORE_SESSION_SECRET: "short-secret" });
    } catch (error) {
      message = (error as Error).message;
    }
    expect(message).toBe("STORE_SESSION_SECRET must be at least 32 characters long.");
  });
});
