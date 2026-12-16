import unittest, json,copy,pathlib
import public_page as page
import server
class Audit(unittest.TestCase):
 def setUp(self):
    self.s=s=json.loads((pathlib.Path(__file__).parent/'seed.json').read_text(encoding='utf8'))
    s['landingpages']['1']=dict(enabled=True,title='Verein',intro='',lead='',claim='',topicIds=[1],modules=[dict(id=k,enabled=True) for k in page.MODULES])
 def test_conflict(self):
    s=self.s;a=s['sessions'][0];b=dict(a,id=99,start='11:30');s['sessions'].append(b)
    self.assertEqual(page.session_advisor(s,a),1);self.assertIsNone(page.session_advisor(s,b))
 def test_visibility(self):
    s=self.s;s['users'][0].update(avatarImage='',photo='data:image/png;base64,AAAA')
    out=page.render(s,1);self.assertNotIn('markus@example.invalid',out);self.assertNotIn('data:image/png;base64,AAAA',out)
 def test_organization(self):
    s=self.s;s['organization'].update(name='Care and Coaching Club',imprint='https://club.invalid/verein',privacy='https://club.invalid/datenschutz',phone='',email='test@club.invalid',website='')
    s['users'][0]['avatarImage']='';out=page.render(s,1)
    self.assertIn('club.invalid/verein',out);self.assertNotIn('netstyle.de',out);self.assertNotIn('src="/logo"',out)
 def test_history(self):
    s=self.s;con=next(x for x in s['contacts'] if x['id']==3)
    page.submit(s,1,dict(first='Anna',last='Test',email=con['email'],kind='reminder',consent='on'))
    self.assertEqual(s['history'][-1]['ref'],1)
 def test_topic(self):
    s=self.s;self.assertNotIn('Automatisierung',page.render(s,1))
    with self.assertRaisesRegex(ValueError,'Beratungsthema'):page.submit(s,1,dict(first='Anna',last='Test',email='a@test.invalid',kind='booking',topic='Automatisierung'))
 def test_inactive(self):
    self.s['sessionTypes'][0]['active']=False
    self.assertIsNone(page.session_advisor(self.s,self.s['sessions'][0]))
    with self.assertRaises(ValueError):page.render(self.s,1)
 def test_named_actor(self):
    s=self.s;u=s['users'][1];s['history']=[dict(id=1,actor=u['name'],owners=[1])]
    self.assertEqual(server.project(s,u)['history'],[])
if __name__=='__main__':unittest.main(verbosity=2)
