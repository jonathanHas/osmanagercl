import com.openbravo.pos.ticket.TaxInfo;
import com.openbravo.pos.ticket.TicketInfo;
import com.openbravo.pos.ticket.TicketLineInfo;
import java.io.FileOutputStream;
import java.io.ObjectOutputStream;
import java.lang.reflect.Field;
import java.util.Date;
import java.util.Properties;

/**
 * Writes the sample ticket of SharedTicketEncoderTest with the real uniCenta
 * 3.91.3 classes, the way the till does. Usage: java Ref out.bin
 */
public class Ref {
    static void set(Object o, String name, Object v) throws Exception {
        Field f = o.getClass().getDeclaredField(name);
        f.setAccessible(true);
        f.set(o, v);
    }

    public static void main(String[] a) throws Exception {
        TicketInfo t = new TicketInfo();
        set(t, "m_sId", "0f8fad5b-d9cb-469f-a165-70867728950e");
        set(t, "m_dDate", new Date(1797336000000L));

        Properties p1 = new Properties();
        p1.setProperty("product.name", "Comté JuraFlore €");
        p1.setProperty("product.taxcategoryid", "000");
        p1.setProperty("osm.pin", "0f8fad5b-d9cb-469f-a165-70867728950e");
        t.addLine(new TicketLineInfo("05b88ee4-3e91-466d-8586-54b2645bee18", 0.35, 45.9,
            new TaxInfo("000", "Tax Zero", "000", null, null, 0.0, false, null), p1));

        Properties p2 = new Properties();
        p2.setProperty("product.name", "Chutney");
        p2.setProperty("product.taxcategoryid", "002");
        t.addLine(new TicketLineInfo("p-2", 2.0, 4.0650406504065,
            new TaxInfo("002", "Tax Standard", "002", null, null, 0.23, false, Integer.valueOf(1)), p2));

        try (ObjectOutputStream out = new ObjectOutputStream(new FileOutputStream(a[0]))) {
            out.writeObject(t);
        }
    }
}
