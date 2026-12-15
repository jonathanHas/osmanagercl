import com.openbravo.pos.ticket.TaxInfo;
import com.openbravo.pos.ticket.TicketInfo;
import com.openbravo.pos.ticket.TicketLineInfo;
import java.io.FileInputStream;
import java.io.ObjectInputStream;
import java.lang.reflect.Field;
import java.util.Properties;
import java.util.TreeSet;

/**
 * Reads a pinned-ticket blob with the real uniCenta 3.91.3 classes and prints
 * what the till would see. Usage: java Dump ticket.bin
 */
public class Dump {
    static Object get(Object o, String name) throws Exception {
        Field f = o.getClass().getDeclaredField(name);
        f.setAccessible(true);
        return f.get(o);
    }

    static String props(Properties p) {
        StringBuilder b = new StringBuilder("{");
        for (String k : new TreeSet<String>(p.stringPropertyNames())) {
            b.append(k).append('=').append(p.getProperty(k)).append("; ");
        }
        return b.append('}').toString();
    }

    public static void main(String[] a) throws Exception {
        TicketInfo t;
        try (ObjectInputStream in = new ObjectInputStream(new FileInputStream(a[0]))) {
            t = (TicketInfo) in.readObject();
            if (in.read() != -1) {
                throw new IllegalStateException("bytes left over after the ticket");
            }
        }
        System.out.println("id=" + t.getId());
        System.out.println("type=" + t.getTicketType() + " number=" + t.getTicketId());
        System.out.println("date=" + t.getDate().getTime());
        System.out.println("customer=" + t.getCustomer());
        System.out.println("properties=" + props(t.getProperties()));
        System.out.println("lines=" + t.getLinesCount());
        for (TicketLineInfo l : t.getLines()) {
            TaxInfo x = l.getTaxInfo();
            System.out.println("line " + get(l, "m_iLine") + " ticket=" + get(l, "m_sTicket")
                + " product=" + l.getProductID() + " attset=" + l.getProductAttSetInstId()
                + " multiply=" + l.getMultiply() + " price=" + l.getPrice()
                + " name=" + l.getProductName());
            System.out.println("  tax id=" + x.getId() + " name=" + x.getName() + " cat=" + x.getTaxCategoryID()
                + " custcat=" + x.getTaxCustCategoryID() + " parent=" + x.getParentID()
                + " rate=" + x.getRate() + " cascade=" + x.isCascade() + " order=" + x.getOrder());
            System.out.println("  attributes=" + props((Properties) get(l, "attributes")));
            System.out.println("  value=" + l.getValue());
        }
        System.out.println("total=" + t.getTotal());
        System.out.println("name=" + t.getName());
    }
}
