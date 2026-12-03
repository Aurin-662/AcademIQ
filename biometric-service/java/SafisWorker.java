import com.machinezoo.sourceafis.FingerprintImage;
import com.machinezoo.sourceafis.FingerprintMatcher;
import com.machinezoo.sourceafis.FingerprintTemplate;

import java.io.BufferedReader;
import java.io.FileDescriptor;
import java.io.FileOutputStream;
import java.io.InputStreamReader;
import java.io.PrintStream;
import java.nio.charset.StandardCharsets;
import java.util.Base64;

public class SafisWorker {
    private static final int DPI = 500;

    public static void main(String[] args) throws Exception {
        BufferedReader in = new BufferedReader(new InputStreamReader(System.in, StandardCharsets.US_ASCII));
        PrintStream out = new PrintStream(new FileOutputStream(FileDescriptor.out), true, "US-ASCII");
        String line;
        while ((line = in.readLine()) != null) {
            out.println(handle(line));
        }
    }

    static String handle(String line) {
        String[] parts = line.split(" ");
        try {
            switch (parts[0]) {
                case "TEMPLATE": {
                    byte[] image = Base64.getDecoder().decode(parts[1]);
                    FingerprintTemplate template = new FingerprintTemplate(new FingerprintImage(image).dpi(DPI));
                    return "OK " + Base64.getEncoder().encodeToString(template.toByteArray());
                }
                case "COMPARE": {
                    FingerprintTemplate probe = new FingerprintTemplate(Base64.getDecoder().decode(parts[1]));
                    FingerprintTemplate candidate = new FingerprintTemplate(Base64.getDecoder().decode(parts[2]));
                    return "OK " + new FingerprintMatcher(probe).match(candidate);
                }
                default:
                    return "ERR bad_op";
            }
        } catch (Throwable t) {
            return "ERR failed";
        }
    }
}
