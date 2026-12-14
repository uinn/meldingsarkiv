import com.fasterxml.jackson.databind.JsonNode;
import com.nimbusds.jwt.JWTClaimsSet;
import io.gravitee.definition.jackson.datatype.GraviteeMapper;
import io.gravitee.definition.model.Api;
import io.gravitee.el.TemplateEngine;
import io.gravitee.gateway.api.http.HttpHeaders;
import java.io.File;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

/**
 * Checks a built /maskinporten update against Gravitee's own code: definition mapper 4.10.31, EL 4.4.1 (as in APIM 4.10.32),
 * Nimbus 9.41.2 (as used by Generate JWT 1.8.0). Usage: Check <template.json> <original-export.json> [expected API name]
 */
public class Check {
    static int failures = 0;

    static void check(String what, Object actual, Object expected) {
        boolean ok = expected == null ? actual == null : expected.equals(actual);
        System.out.printf("%s %-58s %s%n", ok ? "OK  " : "FAIL", what, ok ? "" : "got " + actual + ", expected " + expected);
        if (!ok) failures++;
    }

    public static class Req {
        final HttpHeaders headers;
        Req(HttpHeaders h) { headers = h; }
        public HttpHeaders getHeaders() { return headers; }
    }

    public static class Ctx {
        final Map<String, Object> attributes = new HashMap<>();
        public Map<String, Object> getAttributes() { return attributes; }
    }

    static TemplateEngine engine(HttpHeaders h, Ctx ctx, Map<String, String> props) {
        TemplateEngine te = TemplateEngine.templateEngine();
        te.getTemplateContext().setVariable("request", new Req(h));
        te.getTemplateContext().setVariable("context", ctx);
        te.getTemplateContext().setVariable("properties", props);
        return te;
    }

    static String step(JsonNode steps, String policy, String field) {
        for (JsonNode s : steps) if (s.get("policy").asText().equals(policy)) return s.get("configuration").at(field).asText();
        throw new IllegalStateException(policy);
    }

    public static void main(String[] args) throws Exception {
        io.gravitee.el.spel.context.SecuredResolver.initialize(null); // as the gateway does at startup (built-in whitelist)
        GraviteeMapper mapper = new GraviteeMapper();
        Api api = mapper.readValue(new File(args[0]), Api.class);
        if (args.length > 2) check("mapper: template parses as v2 Api", api.getName(), args[2]); // optional expected name
        else check("mapper: template parses as v2 Api", api.getName() != null && !api.getName().isBlank(), true);
        boolean hasNav = api.getPlans().stream().anyMatch(p -> p.getName().startsWith("NAV"));
        Api orig = mapper.readValue(new File(args[1]), Api.class);
        check("mapper: plans (original + NAV plan if any)", api.getPlans().size(), orig.getPlans().size() + (hasNav ? 1 : 0));
        check("mapper: API flows", api.getFlows().size(), 1);
        check("mapper: original export parses (control)", orig.getName(), api.getName());

        JsonNode t = mapper.readTree(new File(args[0]));
        JsonNode apiSteps = t.at("/flows/0/pre");
        String issuer = step(apiSteps, "policy-generate-jwt", "/issuer");
        String rarClaim = t.at("/flows/0/pre/2/configuration/customClaims/1/value").asText();
        String apiValidation = step(apiSteps, "policy-request-validation", "/rules/0/input");
        if (!hasNav) {
            System.out.println("(no NAV plan: NAV checks skipped)");
        }
        JsonNode nav = null;
        for (JsonNode p : t.get("plans")) if (p.get("name").asText().startsWith("NAV")) nav = p.at("/flows/0/pre");
        if (nav == null) nav = mapper.createArrayNode();
        String navValidation = nav.at("/0/configuration/rules/0/input").asText();
        String issValue = nav.at("/1/configuration/addHeaders/0/value").asText();
        JsonNode freg = null;
        String otherPlan = null; // the first plan that is not the NAV plan, whatever it is called
        for (JsonNode p : t.get("plans")) if (freg == null && !p.get("name").asText().startsWith("NAV")) {
            freg = p.at("/flows/0/pre");
            otherPlan = p.get("name").asText();
        }
        String navKeyAttr = nav.at("/5/configuration/attributes/0/value").asText();
        String fregKeyAttr = null;
        String cacheKey = null;
        if (freg == null) {
            System.out.println("(no plan besides the NAV plan: the other-plan cache key checks are skipped)");
        } else {
            fregKeyAttr = freg.at("/0/configuration/attributes/0/value").asText();
            cacheKey = freg.at("/1/configuration/key").asText(); // same key expression in every plan
            check("cache key reads no request header", cacheKey.contains("#request.headers"), false);
        }
        Map<String, String> props = new HashMap<>();
        for (JsonNode p : t.get("properties")) props.put(p.get("key").asText(), p.get("value").asText());

        // Other plans: client picks iss and scope.
        HttpHeaders h = HttpHeaders.create();
        h.add("iss", "client-x");
        h.add("scope", "freg:read");
        Ctx ctx = new Ctx();
        TemplateEngine te = engine(h, ctx, props);
        check("F1 issuer ['iss'][0]", te.getValue(issuer, String.class), "client-x");
        check("old issuer headers[iss] (today's prod)", te.getValue("{#request.headers[iss]}", String.class), "client-x");
        check("other plan: authorization_details evaluates to null", te.getValue(rarClaim, Object.class), null);
        check("F3 validation, one iss + one scope", te.convert(apiValidation), "true");
        // The cache computes its key at invoke time, after Transform Headers removed iss and scope.
        if (freg != null) {
            ctx.getAttributes().put("mpCacheKey", te.getValue(fregKeyAttr, Object.class));
            HttpHeaders stripped = HttpHeaders.create();
            check("F4 cache key after headers are removed", engine(stripped, ctx, props).convert(cacheKey), otherPlan + "|client-x|freg:read");
        }
        if (hasNav) check("NAV scope check rejects freg scope", te.convert(navValidation), "false");

        JWTClaimsSet other = new JWTClaimsSet.Builder().issuer(te.getValue(issuer, String.class))
            .claim("scope", te.getValue("{#request.headers['scope'][0]}", Object.class))
            .claim("authorization_details", te.getValue(rarClaim, Object.class)).build();
        check("other plan: token has no authorization_details", other.toPayload().toJSONObject().containsKey("authorization_details"), false);

        HttpHeaders noIss = HttpHeaders.create();
        noIss.add("scope", "freg:read");
        check("F3 validation, iss missing", engine(noIss, new Ctx(), props).convert(apiValidation), "false");
        HttpHeaders twoScopes = HttpHeaders.create();
        twoScopes.add("iss", "a");
        twoScopes.add("scope", "s1");
        twoScopes.add("scope", "s2");
        check("F3 validation, two scope headers", engine(twoScopes, new Ctx(), props).convert(apiValidation), "false");

        if (!hasNav) {
            System.out.println(failures == 0 ? "ALL OK" : failures + " FAILED");
            System.exit(failures == 0 ? 0 : 1);
        }
        String navClient = props.get("nav_client_id"); // the values the update was built with
        String sysOrg = props.get("systembruker_orgnr");
        if (navClient == null || navClient.isBlank() || sysOrg == null || sysOrg.isBlank()) {
            System.out.println("FAIL the update has a NAV plan but nav_client_id or systembruker_orgnr is missing or blank");
            System.exit(1);
        }
        // NAV plan: caller sends a NAV scope and a wrong iss; the plan forces iss and builds RAR.
        HttpHeaders hn = HttpHeaders.create();
        hn.add("iss", "attacker-client");
        hn.add("scope", "nav:helseytelser/sykepenger");
        Ctx cn = new Ctx();
        TemplateEngine tn = engine(hn, cn, props);
        check("NAV scope check accepts sykepenger", tn.convert(navValidation), "true");
        hn.set("iss", tn.convert(issValue)); // transform-headers addHeaders = set
        check("NAV plan forces iss", tn.getValue(issuer, String.class), navClient);
        for (int i = 2; i <= 4; i++) {
            JsonNode a = nav.at("/" + i + "/configuration/attributes/0");
            cn.getAttributes().put(a.get("name").asText(), tn.getValue(a.get("value").asText(), Object.class));
        }
        Object rar = tn.getValue(rarClaim, Object.class);
        check("RAR is a List", rar instanceof List, true);
        JWTClaimsSet navClaims = new JWTClaimsSet.Builder().claim("authorization_details", rar).build();
        String json = new com.fasterxml.jackson.databind.ObjectMapper().writeValueAsString(navClaims.toPayload().toJSONObject().get("authorization_details"));
        check("RAR JSON", json,
            "[{\"type\":\"urn:altinn:systemuser\",\"systemuser_org\":{\"authority\":\"iso6523-actorid-upis\",\"ID\":\"0192:" + sysOrg + "\"}}]");
        // The NAV plan's own cache step: the update may hold no other plan to borrow the key expression from.
        String navCacheKey = null;
        for (JsonNode s : nav) if (s.path("policy").asText().equals("cache")) navCacheKey = s.at("/configuration/key").asText(null);
        if (navCacheKey == null || navCacheKey.isBlank()) {
            System.out.println("FAIL the NAV plan has no cache step with a key");
            System.exit(1);
        }
        check("NAV cache key reads no request header", navCacheKey.contains("#request.headers"), false);
        cn.getAttributes().put("mpCacheKey", tn.getValue(navKeyAttr, Object.class));
        check("NAV cache key after headers are removed", engine(HttpHeaders.create(), cn, props).convert(navCacheKey),
            "NAV inntektsmelding plan|" + navClient + "|nav:helseytelser/sykepenger");

        System.out.println(failures == 0 ? "ALL OK" : failures + " FAILED");
        System.exit(failures == 0 ? 0 : 1);
    }
}
